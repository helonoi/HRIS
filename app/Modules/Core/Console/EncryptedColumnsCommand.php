<?php

declare(strict_types=1);

namespace App\Modules\Core\Console;

use App\Modules\Core\Encryption\PiiColumnReport;
use App\Modules\Core\Encryption\PiiKeyRejected;
use App\Modules\Core\Encryption\PiiKeys;
use Illuminate\Console\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/** Bagian bersama perintah data-pribadi. Dijalankan manusia saat kunci diganti, dengan urutan di README.md. */
abstract class EncryptedColumnsCommand extends Command
{
    /** Per kolom dan alasan. Selebihnya hanya dicetak dengan -v. */
    private const int MAX_LISTED = 100;

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            PiiKeys::load();
        } catch (PiiKeyRejected $exception) {
            $this->error($exception->getMessage());
            $this->line('Perintah berhenti sebelum membaca atau mengubah data.');

            return self::FAILURE;
        }

        return parent::execute($input, $output);
    }

    protected function show(PiiColumnReport $report): void
    {
        foreach ($report->counts as $column => $counts) {
            $this->line("{$column}: ".implode(', ', array_map(fn (string $outcome, int $count): string => "{$count} {$outcome}", array_keys($counts), $counts)));
        }

        foreach ($report->failures as $reason => $ids) {
            $listed = $this->output->isVerbose() ? $ids : array_slice($ids, 0, self::MAX_LISTED);
            $rest = count($ids) - count($listed);

            $this->line("Id yang {$reason}: ".implode(', ', $listed).($rest > 0 ? ", dan {$rest} lagi (semuanya tampil dengan -v)" : ''));
        }
    }
}
