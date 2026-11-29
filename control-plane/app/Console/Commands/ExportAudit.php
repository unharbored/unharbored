<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * audit:export — copies audit records the database has not yet sent to somewhere a break-in on
 * this box cannot rewrite: a URL that takes a POST (a log service, another server you own), or a
 * file on a mount this box can only append to.
 *
 * One JSON line per record, each carrying "chain": sha256(previous line's chain + this line
 * without its chain). Change, drop or reorder a line in the copy and every chain after it stops
 * matching; `audit:export --verify=<file>` checks a file. The progress (last record id and last
 * chain) is kept in storage, so a run sends only what is new; losing that file only repeats lines.
 *
 * Records are exported in id order across every team, which is the order they were written.
 */
final class ExportAudit extends Command
{
    public const BATCH = 500;

    protected $signature = 'audit:export {--verify= : Check the hash chain of an exported file instead of exporting}';

    protected $description = 'Send new audit records to AUDIT_EXPORT_URL or AUDIT_EXPORT_FILE, hash chained';

    public function handle(): int
    {
        if (($file = (string) $this->option('verify')) !== '') {
            return $this->verify($file);
        }

        $url = (string) config('control_plane.audit_export_url');
        $path = (string) config('control_plane.audit_export_file');
        if ($url === '' && $path === '') {
            $this->warn('Nothing to do: set AUDIT_EXPORT_URL or AUDIT_EXPORT_FILE.');

            return self::SUCCESS;
        }

        $state = $this->state();
        $sent = 0;

        while (true) {
            $records = DB::table('audit_records')->where('id', '>', $state['id'])->orderBy('id')->limit(self::BATCH)->get();
            if ($records->isEmpty()) {
                break;
            }

            $lines = [];
            foreach ($records as $record) {
                $body = json_encode((array) $record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
                $state['chain'] = hash('sha256', $state['chain'].$body);
                $lines[] = substr($body, 0, -1).',"chain":"'.$state['chain'].'"}';
                $state['id'] = (int) $record->id;
            }

            try {
                $this->send($url, $path, $lines);
            } catch (Throwable $e) {
                $this->error('Export failed, nothing was marked as sent: '.$e->getMessage());

                return self::FAILURE;
            }
            $this->saveState($state);
            $sent += count($lines);
        }

        $this->info("Exported {$sent} audit record(s).");

        return self::SUCCESS;
    }

    /** @param list<string> $lines */
    private function send(string $url, string $path, array $lines): void
    {
        if ($path !== '' && file_put_contents($path, implode("\n", $lines)."\n", FILE_APPEND | LOCK_EX) === false) {
            throw new RuntimeException("cannot append to {$path}");
        }
        if ($url !== '') {
            Http::timeout(30)->post($url, ['lines' => $lines, 'text' => implode("\n", $lines)])->throw();
        }
    }

    private function verify(string $file): int
    {
        if (! is_readable($file)) {
            $this->error("Cannot read {$file}.");

            return self::FAILURE;
        }

        $chain = '';
        $n = 0;
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $n++;
            $cut = strrpos($line, ',"chain":"');
            $given = $cut === false ? '' : substr($line, $cut + 10, 64);
            $chain = hash('sha256', $chain.($cut === false ? $line : substr($line, 0, $cut).'}'));
            if (! hash_equals($chain, $given)) {
                $this->error("Line {$n} does not match its chain: it was changed, or a line before it was removed or reordered.");

                return self::FAILURE;
            }
            $chain = $given;
        }

        $this->info("{$n} line(s) intact.");

        return self::SUCCESS;
    }

    /** @return array{id: int, chain: string} */
    private function state(): array
    {
        $saved = is_file($file = $this->stateFile()) ? json_decode((string) file_get_contents($file), true) : null;

        return ['id' => (int) ($saved['id'] ?? 0), 'chain' => (string) ($saved['chain'] ?? '')];
    }

    /** @param array{id: int, chain: string} $state */
    private function saveState(array $state): void
    {
        file_put_contents($this->stateFile(), json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    }

    private function stateFile(): string
    {
        return storage_path('app/audit-export.json');
    }
}
