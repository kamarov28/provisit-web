<?php

namespace App\Console\Commands;

use App\Services\GoogleSheetsSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class SyncGoogleSheets extends Command
{
    protected $signature = 'provisit:sync-sheets {--source=scheduler : Sumber pemicu sync (scheduler/cli/manual)}';
    protected $description = 'Sinkronisasi satu arah data Master Produk, Customer, dan PIC dari Google Sheets ke database PROVisit';

    public function handle(GoogleSheetsSyncService $syncService): int
    {
        $lock = Cache::lock('provisit_google_sheets_sync_lock', 180);

        if (!$lock->get()) {
            $this->warn('Proses sinkronisasi Google Sheets sedang berjalan di proses lain.');
            return self::FAILURE;
        }

        try {
            $this->info('Memulai sinkronisasi data dari Google Sheets...');
            $summary = $syncService->syncAll((string) $this->option('source'));

            $this->info("Selesai dalam {$summary['duration_seconds']} detik:");
            $this->line("- Principal : {$summary['principals_synced']}");
            $this->line("- Produk    : {$summary['products_synced']}");
            $this->line("- Customer  : {$summary['customers_synced']}");
            $this->line("- PIC       : {$summary['pics_synced']}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Sinkronisasi gagal: ' . $e->getMessage());
            report($e);
            return self::FAILURE;
        } finally {
            $lock->release();
        }
    }
}
