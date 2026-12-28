<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class SyncPackingReport extends Command
{
    protected $signature = 'sync:packing-report';
    protected $description = 'Sinkronisasi data trolley Oracle ke Postgres per nomor bobbin (1 baris = 1 trolley + 1 bobbin)';

    public function handle()
    {
        $this->info('[' . now() . '] Memulai sinkronisasi detail bobbin dari Oracle ke Postgres...');

        $now = Carbon::now();
        $currentTime = $now->format('H:i:s');
        $currentDate = $now->toDateString();

        // =========================================================================
        // 1. ATURAN PENENTUAN SHIFT & WORK DATE
        // =========================================================================
        if ($currentTime >= '06:00:00' && $currentTime < '14:00:00') {
            $shift = 1;
            $workDate = $currentDate;
            $startTime = '06:00:00';
            $endTime = '14:00:00';
        } elseif ($currentTime >= '14:00:00' && $currentTime < '22:00:00') {
            $shift = 2;
            $workDate = $currentDate;
            $startTime = '14:00:00';
            $endTime = '22:00:00';
        } else {
            $shift = 3;
            if ($currentTime >= '00:00:00' && $currentTime < '06:00:00') {
                $workDate = $now->subDay()->toDateString();
            } else {
                $workDate = $currentDate;
            }
            $startTime = '22:00:00';
            $endTime = '06:00:00';
        }

        try {
            // =========================================================================
            // 2. MEKANISME AUTO-RESET & MOVE TO HISTORY
            // =========================================================================
            $oldDataExists = DB::connection('pgsql_reporting')
                ->table('trolley_progress')
                ->where('work_date', '<', $workDate)
                ->exists();

            if ($oldDataExists) {
                $this->info('[' . now() . '] Mendeteksi pergantian hari kerja baru. Memindahkan data lama ke history...');

                DB::connection('pgsql_reporting')->transaction(function () use ($workDate) {
                    $oldData = DB::connection('pgsql_reporting')
                        ->table('trolley_progress')
                        ->where('work_date', '<', $workDate)
                        ->get();

                    $historyPayload = [];
                    foreach ($oldData as $item) {
                        $historyPayload[] = [
                            'work_date'   => $item->work_date,
                            'shift'       => $item->shift,
                            'trolley_no'  => $item->trolley_no,
                            'merge_code'  => $item->merge_code,
                            'qty_max'     => $item->qty_max,
                            'scanned'     => $item->scanned,
                            'remaining'   => $item->remaining,
                            'progress'    => $item->progress,
                            'status'      => $item->status,
                            'bobbin_list' => $item->bobbin_list,
                            'created_at'  => $item->created_at,
                            'updated_at'  => $item->updated_at,
                            'moved_at'    => now()
                        ];
                    }

                    if (!empty($historyPayload)) {
                        foreach (array_chunk($historyPayload, 100) as $chunkHistory) {
                            DB::connection('pgsql_reporting')
                                ->table('trolley_progress_history')
                                ->insert($chunkHistory);
                        }
                    }

                    DB::connection('pgsql_reporting')
                        ->table('trolley_progress')
                        ->where('work_date', '<', $workDate)
                        ->delete();
                });

                $this->info('[' . now() . '] Sukses memindahkan data lama ke tabel history!');
            }

            // =========================================================================
            // 3. QUERY DATA DETAIL BERJALAN DARI ORACLE
            // =========================================================================
            $startDateTime = Carbon::parse($workDate . ' ' . $startTime)->format('Y-m-d H:i:s');
            $endDateTime = $shift == 3
                ? Carbon::parse($workDate . ' ' . $startTime)->addHours(8)->format('Y-m-d H:i:s')
                : Carbon::parse($workDate . ' ' . $endTime)->format('Y-m-d H:i:s');

            $sqlOracle = "
                SELECT 
                    A.TROLLYNO, 
                    A.\"MERGE\" AS MERGE_CODE, 
                    A.BOBINNO,
                    B.TOTAL_SCAN
                FROM XMF_TX_POY A
                INNER JOIN (
                    SELECT TROLLYNO, \"MERGE\", COUNT(DISTINCT BOBINNO) AS TOTAL_SCAN
                    FROM XMF_TX_POY
                    WHERE CREATEDAT >= TO_DATE(:start_time1, 'YYYY-MM-DD HH24:MI:SS')
                      AND CREATEDAT < TO_DATE(:end_time1, 'YYYY-MM-DD HH24:MI:SS')
                    GROUP BY TROLLYNO, \"MERGE\"
                ) B ON A.TROLLYNO = B.TROLLYNO AND A.\"MERGE\" = B.\"MERGE\"
                WHERE A.CREATEDAT >= TO_DATE(:start_time2, 'YYYY-MM-DD HH24:MI:SS')
                  AND A.CREATEDAT < TO_DATE(:end_time2, 'YYYY-MM-DD HH24:MI:SS')
                  AND (UPPER(A.TROLLYNO) LIKE '%3T%' OR UPPER(A.TROLLYNO) LIKE '%CP3Y%')
                ORDER BY A.TROLLYNO, A.BOBINNO
            ";

            $queryOracle = DB::connection('oracle')->select($sqlOracle, [
                'start_time1' => $startDateTime,
                'end_time1'   => $endDateTime,
                'start_time2' => $startDateTime,
                'end_time2'   => $endDateTime,
            ]);

            if (empty($queryOracle)) {
                $this->info('Tidak ada data transaksi di Oracle untuk shift ini.');
                return 0;
            }

            // =========================================================================
            // 4. MAPPING DATA MENGGUNAKAN STATEMENT RAW SQL (ANTI SINTAKS ERROR)
            //    + DEDUP: cegah baris duplikat (trolley_no + bobbin_list yang sama)
            //      supaya tidak kena error Postgres:
            //      "ON CONFLICT DO UPDATE command cannot affect row a second time"
            //      Catatan: bobbin dengan nomor SAMA tapi TROLLEY BEDA tetap diperbolehkan.
            // =========================================================================
            $valueRows = [];
            $seenKeys  = []; // tracking kombinasi trolley_no + bobbin_list yang sudah diproses
            $currentTimestamp = now()->format('Y-m-d H:i:s');
            $duplicateCount = 0;

            foreach ($queryOracle as $row) {
                $qtyMax = 24;

                $trolleyNo    = trim(strval($row->trollyno ?? $row->TROLLYNO ?? ''));
                $mergeCode    = trim(strval($row->merge_code ?? $row->MERGE_CODE ?? ''));
                $scanned      = intval($row->total_scan ?? $row->TOTAL_SCAN ?? 0);
                $singleBobbin = trim(strval($row->bobinno ?? $row->BOBINNO ?? ''));

                if ($trolleyNo === '' || $singleBobbin === '') {
                    continue;
                }

                // --- DEDUP: kombinasi trolley_no + bobbin_list harus unik per batch ---
                $dedupKey = $trolleyNo . '|' . $singleBobbin;
                if (isset($seenKeys[$dedupKey])) {
                    $duplicateCount++;
                    continue; // sudah pernah diproses, lewati baris duplikat ini
                }
                $seenKeys[$dedupKey] = true;
                // -----------------------------------------------------------------------

                $remaining = $qtyMax - $scanned;
                $progress  = $qtyMax > 0 ? round(($scanned / $qtyMax) * 100, 2) : 0;
                $status    = $remaining <= 0 ? 'COMPLETED' : 'IN_PROGRESS';

                $valueRows[] = sprintf(
                    "('%s', %d, '%s', '%s', %d, %d, %d, %f, '%s', '%s', '%s', '%s')",
                    $workDate,
                    $shift,
                    addslashes($trolleyNo),
                    addslashes($mergeCode),
                    $qtyMax,
                    $scanned,
                    ($remaining >= 0 ? $remaining : 0),
                    ($progress > 100 ? 100.00 : $progress),
                    $status,
                    addslashes($singleBobbin),
                    $currentTimestamp,
                    $currentTimestamp
                );
            }

            if ($duplicateCount > 0) {
                $this->info('[' . now() . '] Melewati ' . $duplicateCount . ' baris duplikat (trolley_no + bobbin_list sama).');
            }

            if (!empty($valueRows)) {
                $this->info('[' . now() . '] Memproses total ' . count($valueRows) . ' baris bobbin ke Postgres...');

                $chunks = array_chunk($valueRows, 100);

                foreach ($chunks as $chunk) {
                    $valuesSql = implode(', ', $chunk);

                    $rawUpsertSql = "
                        INSERT INTO \"trolley_progress\" (
                            \"work_date\", \"shift\", \"trolley_no\", \"merge_code\", 
                            \"qty_max\", \"scanned\", \"remaining\", \"progress\", 
                            \"status\", \"bobbin_list\", \"created_at\", \"updated_at\"
                        ) VALUES $valuesSql
                        ON CONFLICT (\"work_date\", \"shift\", \"trolley_no\", \"bobbin_list\") 
                        DO UPDATE SET 
                            \"merge_code\" = EXCLUDED.\"merge_code\", 
                            \"qty_max\"     = EXCLUDED.\"qty_max\", 
                            \"scanned\"     = EXCLUDED.\"scanned\", 
                            \"remaining\"   = EXCLUDED.\"remaining\", 
                            \"progress\"    = EXCLUDED.\"progress\", 
                            \"status\"      = EXCLUDED.\"status\", 
                            \"updated_at\"   = EXCLUDED.\"updated_at\"
                    ";

                    DB::connection('pgsql_reporting')->statement($rawUpsertSql);
                }

                $this->info('Sukses sinkronisasi total ' . count($valueRows) . ' baris data bobbin ke Postgres.');
            }

        } catch (\Exception $e) {
            $this->error('Eror Sinkronisasi: ' . $e->getMessage());
        }

        return 0;
    }
}