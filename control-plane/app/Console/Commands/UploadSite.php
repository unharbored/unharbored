<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lib\Operations\OperationRunner;
use App\Lib\Operations\Operations;
use App\Lib\Sites\StaticPacker;
use App\Lib\Sites\StaticVersions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * site:upload: save a directory or a zip as a new version of an upload site, and deploy it.
 */
final class UploadSite extends Command
{
    protected $signature = 'site:upload {site : The application name, or node/name when two servers share one} {path : A directory or a .zip} {--label= : A note shown beside the version}';

    protected $description = 'Save a directory or zip as a new version of an upload site and deploy it';

    public function handle(StaticPacker $packer, StaticVersions $versions, OperationRunner $runner, Operations $operations): int
    {
        $ref = (string) $this->argument('site');
        $query = DB::table('sites')->whereNull('archived_at');
        if (str_contains($ref, '/')) {
            [$node, $name] = explode('/', $ref, 2);
            $query->where('node_id', $node)->where('name', $name);
        } else {
            $query->where('name', $ref);
        }
        $matches = $query->get();
        if ($matches->count() !== 1) {
            $this->error($matches->isEmpty() ? "No site {$ref}." : "{$ref} is on several servers; say which as node/name.");

            return self::FAILURE;
        }
        $site = $matches->first();
        if (! StaticVersions::isUpload($site)) {
            $this->error("{$ref} is deployed from a repository, not from uploaded files.");

            return self::FAILURE;
        }

        $path = (string) $this->argument('path');
        try {
            $packed = is_dir($path) ? $packer->packDirectory($path) : $packer->packZip($path);
            $version = $versions->save($site, $packed, $this->option('label') ?: null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        foreach ($packed['warnings'] as $warning) {
            $this->warn($warning);
        }
        $this->line(sprintf('Saved version %d: %d files, %s bytes, sha256 %s.', $version->number, $version->file_count, number_format($version->size_bytes), substr($version->sha256, 0, 12)));

        $id = $runner->recordDeploy((int) $site->id, 'cli', 'artisan');
        $status = $runner->run($id, fn (string $line) => $this->line($line));
        $op = $operations->find($id);
        if ($status !== 'succeeded') {
            $this->error((string) $op->error);

            return self::FAILURE;
        }
        $this->info("Live: {$op->release_id}.");

        return self::SUCCESS;
    }
}
