<?php

declare(strict_types=1);

namespace App\Lib\Sites;

use App\Lib\Audit\Actor;
use App\Lib\Audit\AuditLog;
use App\Lib\Cloud\Spaces;
use App\Lib\Servers\ServerStack;
use Illuminate\Http\File;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use Throwable;

/**
 * The saved versions of an upload site: keeping a packed version, the address a server
 * fetches it from, and the recipe that puts it on the server.
 *
 * Where a version is kept: a site with a bucket has it put there at save time. Without one,
 * the control plane holds it on its own disk only until a deploy has put it on the server,
 * which then keeps it under /var/lib/cloud-manager/static.
 */
final class StaticVersions
{
    /** Seconds the address a server fetches a version from stays valid. */
    private const ADDRESS_SECONDS = 300;

    /** How many saved versions an application keeps. */
    public const KEEP = 20;

    public function __construct(private readonly AuditLog $audit) {}

    public static function isUpload(stdClass $site): bool
    {
        return ($site->source ?? 'git') === 'upload';
    }

    /** Where a version lives on a server: root-owned, beside the releases. */
    public static function serverPath(stdClass $site, stdClass $version): string
    {
        return "/var/lib/cloud-manager/static/{$site->name}/{$version->number}.tar.gz";
    }

    public function latest(stdClass $site): ?stdClass
    {
        return DB::table('site_versions')->where('site_id', $site->id)->orderByDesc('number')->first();
    }

    public function find(stdClass $site, int $number): ?stdClass
    {
        return DB::table('site_versions')->where('site_id', $site->id)->where('number', $number)->first();
    }

    /**
     * Saves a packed version (what StaticPacker returned) and takes the packed file away.
     *
     * @param  array{path: string, sha256: string, size: int, files: int, list_hash: string, warnings: list<string>}  $packed
     */
    public function save(stdClass $site, array $packed, ?string $label, ?Actor $actor = null): stdClass
    {
        if (! self::isUpload($site)) {
            throw new InvalidArgumentException("{$site->name} is deployed from a repository, not from uploaded files.");
        }
        try {
            $number = (int) DB::table('site_versions')->where('site_id', $site->id)->max('number') + 1;
            $bucket = ($site->bucket_id ?? null) !== null;
            if ($bucket) {
                $artifact = app(Deployer::class)->artifact($site, "static-{$number}");
                $put = Http::timeout(300)->withBody((string) file_get_contents($packed['path']), 'application/gzip')->put($artifact['put']);
                if (! $put->successful()) {
                    throw new RuntimeException("The bucket refused the upload (HTTP {$put->status()}).");
                }
            } else {
                Storage::disk('local')->putFileAs($this->directory($site), new File($packed['path']), "{$number}.tar.gz");
            }
        } finally {
            @unlink($packed['path']);
        }

        $id = DB::table('site_versions')->insertGetId([
            'site_id' => $site->id,
            'number' => $number,
            'label' => $label,
            'size_bytes' => $packed['size'],
            'file_count' => $packed['files'],
            'sha256' => $packed['sha256'],
            'storage' => $bucket ? 'bucket' : 'server',
            'saved_by' => $actor?->id ?? $actor?->label,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->audit->record(
            organizationId: $site->organization_id,
            actor: $actor ?? Actor::system('control-plane'),
            action: 'site.version_saved',
            resourceType: 'site',
            resourceId: "{$site->node_id}/{$site->name}",
            metadata: ['version' => $number, 'files' => $packed['files'], 'file_list_sha256' => $packed['list_hash']],
        );

        $this->prune($site, $actor);

        return DB::table('site_versions')->where('id', $id)->first();
    }

    /**
     * The address a server fetches the version from, or null when the control plane no longer
     * holds it (the server already has its own copy).
     */
    public function address(stdClass $site, stdClass $version): ?string
    {
        if ($version->storage === 'bucket') {
            return app(Deployer::class)->artifact($site, "static-{$version->number}")['get'];
        }
        if (! Storage::disk('local')->exists($this->file($site, $version))) {
            return null;
        }

        return URL::temporarySignedRoute('static.version', now()->addSeconds(self::ADDRESS_SECONDS), ['version' => $version->id]);
    }

    /** The control plane's copy of a version, for the signed download route. */
    public function localFile(stdClass $version): ?string
    {
        $path = "static-uploads/{$version->site_id}/{$version->number}.tar.gz";

        return Storage::disk('local')->exists($path) ? Storage::disk('local')->path($path) : null;
    }

    /**
     * Fetch stage for a version: the tarball onto the server and checked against the saved
     * SHA-256, then extracted into the release as the deploy user. Links are refused, and
     * nothing of the archive's owners or modes is kept.
     *
     * @return list<array{name: string, steps: list<array<string, mixed>>}>
     */
    public function fetchRecipes(stdClass $site, stdClass $version, string $releasePath, ?string $address): array
    {
        $file = self::serverPath($site, $version);
        $fetch = 'set -eu; f=$1; url=$2; sum=$3; install -d -m 755 /var/lib/cloud-manager/static "$(dirname "$f")"; '
            .'if [ -f "$f" ] && echo "$sum  $f" | sha256sum -c - >/dev/null 2>&1; then echo "kept copy matches"; '
            .'elif [ -n "$url" ]; then curl -fsS --retry 3 -o "$f.part" "$url"; mv "$f.part" "$f"; fi; '
            .'echo "$sum  $f" | sha256sum -c -; chmod 644 "$f"';
        $extract = 'set -eu; f=$1; dest=$2; '
            .'if tar -tzf "$f" | grep -Eq \'(^/|(^|/)\.\.(/|$))\'; then echo "archive has an absolute or .. path"; exit 1; fi; '
            .'if tar -tvzf "$f" | cut -c1 | grep -q \'[lh]\'; then echo "archive holds a link"; exit 1; fi; '
            .'mkdir -p "$dest"; tar -xzf "$f" -C "$dest" --no-same-owner --no-same-permissions';

        return [['name' => "fetch-{$site->name}", 'steps' => [
            ['id' => 'fetch-version', 'type' => 'command', 'name' => 'sh',
                'args' => ['-c', $fetch, 'sh', $file, (string) $address, $version->sha256],
                'description' => "version {$version->number} fetched and checked against its SHA-256"],
            ['id' => 'extract-version', 'type' => 'command', 'name' => 'runuser',
                'args' => ['-u', ServerStack::DEPLOY_USER, '--', 'sh', '-c', $extract, 'sh', $file, $releasePath],
                'description' => "version {$version->number} extracted into the release"],
        ]]];
    }

    /** A version is on every server: record the release, and let the control plane drop its copy. */
    public function deployed(stdClass $site, stdClass $version, string $releaseId, ?Actor $actor = null): void
    {
        DB::table('site_versions')->where('id', $version->id)->update(['release_id' => $releaseId, 'updated_at' => now()]);
        if ($version->storage === 'server') {
            Storage::disk('local')->delete($this->file($site, $version));
        }
        $this->audit->record(
            organizationId: $site->organization_id,
            actor: $actor ?? Actor::system('control-plane'),
            action: 'site.version_deployed',
            resourceType: 'site',
            resourceId: "{$site->node_id}/{$site->name}",
            metadata: ['version' => $version->number, 'release' => $releaseId],
        );
    }

    /** The versions, newest first, each marked live when it is the release the site is serving. @return list<stdClass> */
    public function list(stdClass $site): array
    {
        return DB::table('site_versions')->where('site_id', $site->id)->orderByDesc('number')->get()
            ->map(function (stdClass $v) use ($site): stdClass {
                $v->live = $v->release_id !== null && $v->release_id === $site->current_release;

                return $v;
            })->all();
    }

    /**
     * Deletes a saved version: its record, the control plane's copy, the bucket object and the
     * copy on each server. The version that is live cannot be deleted. A server or bucket that
     * cannot be reached is skipped: what is left there is only a file nobody reads.
     */
    public function delete(stdClass $site, int $number, ?Actor $actor = null): void
    {
        $version = $this->find($site, $number) ?? throw new InvalidArgumentException("{$site->name} has no version {$number}.");
        if ($version->release_id !== null && $version->release_id === $site->current_release) {
            throw new InvalidArgumentException("Version {$number} is live. Deploy another version first, then delete it.");
        }
        Storage::disk('local')->delete($this->file($site, $version));
        if ($version->storage === 'bucket') {
            try {
                $object = app(Deployer::class)->artifact($site, "static-{$number}");
                Http::timeout(30)->delete(Spaces::presign('DELETE', $object['endpoint'], $object['bucket'], $object['object'], $object['key'], $object['secret'], 300));
            } catch (Throwable) {
                // The bucket is the team's own and cannot be reached now; the object stays there.
            }
        }
        try {
            app(Deployer::class)->dropVersionFile($site, $version);
        } catch (Throwable) {
            // The server is not connected; its copy of the file stays until the server is.
        }
        DB::table('site_versions')->where('id', $version->id)->delete();
        $this->audit->record(
            organizationId: $site->organization_id,
            actor: $actor ?? Actor::system('control-plane'),
            action: 'site.version_deleted',
            resourceType: 'site',
            resourceId: "{$site->node_id}/{$site->name}",
            metadata: ['version' => $number],
        );
    }

    /** Keeps the newest KEEP versions, and the live one wherever it falls. */
    public function prune(stdClass $site, ?Actor $actor = null): void
    {
        foreach (array_slice($this->list($site), self::KEEP) as $old) {
            if (! $old->live) {
                $this->delete($site, (int) $old->number, $actor);
            }
        }
    }

    private function directory(stdClass $site): string
    {
        return "static-uploads/{$site->id}";
    }

    private function file(stdClass $site, stdClass $version): string
    {
        return $this->directory($site)."/{$version->number}.tar.gz";
    }
}
