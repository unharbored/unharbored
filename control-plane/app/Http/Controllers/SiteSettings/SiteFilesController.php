<?php

declare(strict_types=1);

namespace App\Http\Controllers\SiteSettings;

use App\Lib\Auth\Org;
use App\Lib\Operations\OperationRunner;
use App\Lib\Sites\StaticPacker;
use App\Lib\Sites\StaticVersions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response;

/** The Files tab of an upload application: saving a version from pasted or uploaded files, deploying one, deleting one. */
final class SiteFilesController extends SiteSettingsBase
{
    /** Versions a team may save in an hour. */
    private const SAVES_PER_HOUR = 60;

    /** Saves what was pasted (`pasted`: path and content) and uploaded (`files`, with `paths` beside them, or one zip) as the next version. */
    public function save(Request $request, int $site): Response|RedirectResponse
    {
        Gate::authorize('deploy');
        $row = $this->row($site);
        $data = $request->validate([
            'label' => 'nullable|string|max:120',
            'deploy' => 'boolean',
            'pasted' => 'array|max:200',
            'pasted.*.path' => 'required_with:pasted.*.content|string|max:200',
            'pasted.*.content' => 'nullable|string',
            'files' => 'array|max:'.StaticPacker::MAX_FILES,
            'files.*' => 'file',
            'paths' => 'array',
            'paths.*' => 'nullable|string|max:300',
        ]);
        $key = 'static-saves:'.Org::id();
        if (RateLimiter::tooManyAttempts($key, self::SAVES_PER_HOUR)) {
            throw ValidationException::withMessages(['files' => 'This team has saved a lot of versions in the last hour. Try again later.']);
        }

        $packer = app(StaticPacker::class);
        $versions = app(StaticVersions::class);
        try {
            $uploads = $request->file('files', []);
            $zip = count($uploads) === 1 && strtolower($uploads[0]->getClientOriginalExtension()) === 'zip' && count($data['pasted'] ?? []) === 0;
            if ($zip) {
                $packed = $packer->packZip($uploads[0]->getRealPath());
            } else {
                $files = [];
                foreach ($data['pasted'] ?? [] as $item) {
                    if (trim((string) ($item['path'] ?? '')) !== '') {
                        $files[trim((string) $item['path'])] = (string) ($item['content'] ?? '');
                    }
                }
                foreach ($uploads as $i => $file) {
                    $files[($data['paths'][$i] ?? '') !== '' ? $data['paths'][$i] : $file->getClientOriginalName()] = (string) file_get_contents($file->getRealPath());
                }
                if ($files === []) {
                    throw new InvalidArgumentException('Add at least one file: paste one, or choose files or a zip.');
                }
                $packed = $packer->packFiles($files);
            }
            $warnings = $packed['warnings'];
            $version = $versions->save($row, $packed, ($data['label'] ?? '') ?: null, $this->actor());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['files' => $e->getMessage()]);
        }
        RateLimiter::hit($key, 3600);

        if ($request->boolean('deploy')) {
            return $this->toOperation(app(OperationRunner::class)->queueDeploy($row->id, 'console', $this->email(), null, (int) $version->number));
        }

        return $this->saved("Saved as version {$version->number}.".($warnings === [] ? '' : ' '.implode(' ', $warnings)));
    }

    /** Puts a saved version live: the newest, or an older one (a rollback). */
    public function deploy(Request $request, int $site): Response
    {
        Gate::authorize('deploy');
        $row = $this->row($site);
        $number = $request->integer('version');
        try {
            return $this->toOperation(app(OperationRunner::class)->queueDeploy($row->id, 'console', $this->email(), null, $number));
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['files' => $e->getMessage()]);
        }
    }

    public function delete(Request $request, int $site): RedirectResponse
    {
        Gate::authorize('deploy');
        $row = $this->row($site);
        try {
            app(StaticVersions::class)->delete($row, $request->integer('version'), $this->actor());
        } catch (InvalidArgumentException $e) {
            throw ValidationException::withMessages(['files' => $e->getMessage()]);
        }

        return $this->saved('Deleted.');
    }
}
