<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use OpenApi\Annotations as OA;

/**
 * @OA\Tag(
 *     name="Dashboard",
 *     description="Dashboard Monitoring"
 * )
 */
class DashboardController extends Controller
{
    /**
     * Nama koneksi Postgres yang dipakai untuk reporting.
     * Samakan dengan yang dipakai di SyncPackingReport.php
     */
    private const CONNECTION = 'pgsql_reporting';

    /**
     * Mapping label shift FE (A/B/C) <-> angka shift di DB (1/2/3).
     */
    private const SHIFT_LABEL_MAP = [
        'A' => 1,
        'B' => 2,
        'C' => 3,
    ];

    /**
     * Konversi status DB (IN_PROGRESS / COMPLETED)
     */
    private function mapStatus(string $status): string
    {
        return $status === 'COMPLETED'
            ? 'FINISH'
            : 'PROCESS';
    }

    /**
     * Konversi parameter shift.
     */
    private function resolveShiftParam(?string $shiftParam): ?int
    {
        if (empty($shiftParam)) {
            return null;
        }

        $shiftParam = strtoupper(trim($shiftParam));

        if (isset(self::SHIFT_LABEL_MAP[$shiftParam])) {
            return self::SHIFT_LABEL_MAP[$shiftParam];
        }

        if (is_numeric($shiftParam)) {
            return (int) $shiftParam;
        }

        return null;
    }

    /**
     * Query dasar mengambil summary trolley.
     */
    private function getTrolleySummary(string $date, ?int $shift = null)
    {
        $liveQuery = DB::connection(self::CONNECTION)
            ->table('trolley_progress')
            ->select([
                'work_date',
                'shift',
                'trolley_no',
                'merge_code',
                'qty_max',
                'scanned',
                'remaining',
                'progress',
                'status',
                'updated_at',
            ])
            ->where('work_date', $date);

        $historyQuery = DB::connection(self::CONNECTION)
            ->table('trolley_progress_history')
            ->select([
                'work_date',
                'shift',
                'trolley_no',
                'merge_code',
                'qty_max',
                'scanned',
                'remaining',
                'progress',
                'status',
                'updated_at',
            ])
            ->where('work_date', $date);

        if ($shift !== null) {
            $liveQuery->where('shift', $shift);
            $historyQuery->where('shift', $shift);
        }

        $unionSql = $liveQuery->unionAll($historyQuery);

        $rows = DB::connection(self::CONNECTION)
            ->query()
            ->fromSub($unionSql, 'merged')
            ->select([
                'work_date',
                'shift',
                'trolley_no',
                'merge_code',
                'qty_max',
                'scanned',
                'remaining',
                'progress',
                'status',
                'updated_at',
            ])
            ->orderBy('trolley_no')
            ->orderByDesc('updated_at')
            ->get();

        $seen = [];
        $result = collect();

        foreach ($rows as $row) {

            $key = $row->shift . '|' . $row->trolley_no;

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $result->push($row);
        }

        return $result;
    }

    /**
     * @OA\Get(
     *     path="/api/dashboard/kpi",
     *     operationId="dashboardKpi",
     *     tags={"Dashboard"},
     *     summary="Dashboard KPI",
     *     description="Menampilkan KPI Dashboard",
     *
     *     @OA\Parameter(
     *         name="date",
     *         in="query",
     *         required=false,
     *         description="Tanggal (YYYY-MM-DD)",
     *         @OA\Schema(type="string", format="date", example="2026-07-03")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Success",
     *
     *         @OA\JsonContent(
     *             @OA\Property(property="actual", type="integer", example=2500),
     *             @OA\Property(property="trolley", type="integer", example=120),
     *             @OA\Property(property="reject", type="integer", example=5),
     *             @OA\Property(property="trolley_target", type="integer", example=500),
     *             @OA\Property(property="trolley_percent", type="number", format="float", example=24.0)
     *         )
     *     )
     * )
     */
    public function kpi(Request $request): JsonResponse
    {
        $date = $request->query('date', Carbon::now()->toDateString());

        $summary = $this->getTrolleySummary($date);

        $actual = (int) $summary->sum('scanned');

        $trolley = $summary->count();

        $reject = 0;

        $trolleyTarget = (int) env('DASHBOARD_TROLLEY_TARGET', 500);

        $trolleyPercent = $trolleyTarget > 0
            ? round(($trolley / $trolleyTarget) * 100, 2)
            : 0;

        return response()->json([
            'actual' => $actual,
            'trolley' => $trolley,
            'reject' => $reject,
            'trolley_target' => $trolleyTarget,
            'trolley_percent' => $trolleyPercent,
        ]);
    }

    /**
     * @OA\Get(
     *     path="/api/dashboard/shift",
     *     operationId="dashboardShift",
     *     tags={"Dashboard"},
     *     summary="Dashboard Shift",
     *     description="Menampilkan statistik scan per shift",
     *
     *     @OA\Parameter(
     *         name="date",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", format="date", example="2026-07-03")
     *     ),
     *
     *     @OA\Parameter(
     *         name="shift",
     *         in="query",
     *         required=false,
     *         description="Filter Shift A/B/C atau 1/2/3",
     *         @OA\Schema(type="string", example="A")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Success",
     *
     *         @OA\JsonContent(
     *             type="array",
     *             @OA\Items(
     *                 @OA\Property(property="shift", type="string", example="1"),
     *                 @OA\Property(property="total_scan", type="integer", example=320),
     *                 @OA\Property(property="total_trolley", type="integer", example=15)
     *             )
     *         )
     *     )
     * )
     */
    public function shift(Request $request): JsonResponse
    {
        $date = $request->query('date', Carbon::now()->toDateString());

        $shiftFilter = $this->resolveShiftParam($request->query('shift'));

        $summary = $this->getTrolleySummary($date, $shiftFilter);

        $grouped = $summary
            ->groupBy('shift')
            ->map(function ($items, $shiftKey) {

                return [
                    'shift' => (string) $shiftKey,
                    'total_scan' => (int) $items->sum('scanned'),
                    'total_trolley' => $items->count(),
                ];
            })
            ->values()
            ->sortBy('shift')
            ->values();

        return response()->json($grouped);
    }

    /**
     * @OA\Get(
     *     path="/api/dashboard/trolley-progress",
     *     operationId="dashboardTrolleyProgress",
     *     tags={"Dashboard"},
     *     summary="Progress Trolley",
     *     description="Menampilkan progress setiap trolley",
     *
     *     @OA\Parameter(
     *         name="date",
     *         in="query",
     *         required=false,
     *         @OA\Schema(type="string", format="date", example="2026-07-03")
     *     ),
     *
     *     @OA\Response(
     *         response=200,
     *         description="Success",
     *
     *         @OA\JsonContent(
     *             type="array",
     *             @OA\Items(
     *                 @OA\Property(property="trolley_no", type="string", example="3T261820111"),
     *                 @OA\Property(property="merge_no", type="string", example="43749"),
     *                 @OA\Property(property="shift", type="string", example="2"),
     *                 @OA\Property(property="qty_max", type="integer", example=24),
     *                 @OA\Property(property="scanned", type="integer", example=20),
     *                 @OA\Property(property="remaining", type="integer", example=4),
     *                 @OA\Property(property="status", type="string", example="PROCESS")
     *             )
     *         )
     *     )
     * )
     */
    public function trolleyProgress(Request $request): JsonResponse
    {
        $date = $request->query('date', Carbon::now()->toDateString());

        $summary = $this->getTrolleySummary($date);

        $result = $summary->map(function ($row) {

            return [
                'trolley_no' => $row->trolley_no,
                'merge_no' => $row->merge_code,
                'shift' => (string) $row->shift,
                'qty_max' => (int) $row->qty_max,
                'scanned' => (int) $row->scanned,
                'remaining' => (int) $row->remaining,
                'status' => $this->mapStatus($row->status),
            ];
        })->values();

        return response()->json($result);
    }
}