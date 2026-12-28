<?php 

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class POYTrolleyController extends Controller
{
    /**
     * Log request + response secara otomatis
     */
private function logRequestResponse(callable $func, Request $request)
{
    $context = [
        'method' => $request->method(),
        'uri'    => $request->fullUrl(),
    ];

    try {
        return $func();

    } catch (ValidationException $ve) {
        try {
            DB::connection('oracle')->rollBack();
        } catch (\Throwable $e) {
            //
        }

        return response()->json([
            'error'   => 'Validation error',
            'details' => $ve->errors(),
        ], 422);

    } catch (\Throwable $e) {
        try {
            DB::connection('oracle')->rollBack();
        } catch (\Throwable $rollbackError) {
            //
        }

        Log::error('Server error', array_merge($context, [
            'exception' => $e->getMessage(),
            'trace'     => $e->getTraceAsString(),
        ]));

        return response()->json([
            'error'   => 'Server error',
            'details' => $e->getMessage(),
        ], 500);
    }
}

  /**
 * @OA\Get(
 *     path="/api/trolley-transactions/test-connection",
 *     tags={"PoyTransaction"},
 *     summary="Test connection to POY Transactions API",
 *     @OA\Response(response=200, description="Connection successful"),
 *     @OA\Response(response=500, description="Connection failed")
 * )
 */
public function testConnection(Request $request)
{
    try {
        // Bisa tambahkan cek database atau layanan lain kalau mau lebih realistis
        return response()->json([
            'status'  => 'success',
            'message' => 'API connection successful',
            'code'    => 200,
        ], 200);
    } catch (\Throwable $e) {
        return response()->json([
            'status'  => 'error',
            'message' => 'API connection failed',
            'code'    => 500,
            'error'   => $e->getMessage(),
        ], 500);
    }
}

/**
     * @OA\Get(
     *     path="/api/trolley-transactions/merge",
     *     tags={"PoyTransaction"},
     *     summary="Get list of MERGE codes",
     *     @OA\Parameter(name="box_no", in="query", required=false, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="List of merge codes"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
public function getMerge(Request $request)
{
    return $this->logRequestResponse(function () use ($request) {

        $trolleyNo = strtoupper(trim(
            $request->query('trolley_no')
            ?? $request->query('box_no')
            ?? ''
        ));

        if ($trolleyNo === '') {
            return response()->json([
                'success' => false,
                'message' => 'trolley_no wajib diisi'
            ], 422);
        }

        $merge = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->whereRaw('TRIM(TROLLYNO) = ?', [$trolleyNo])
            ->where('STATUSBOBIN', 1)
            ->value('MERGE');

        return response()->json([
            'success' => true,
            'trolley_no' => $trolleyNo,
            'merge' => trim($merge ?? '')
        ]);

    }, $request);
}

    /**
     * @OA\Get(
     *     path="/api/trolley-transactions",
     *     tags={"PoyTransaction"},
     *     summary="Get list of POY transactions with pagination",
     *     @OA\Parameter(name="page", in="query", @OA\Schema(type="integer")),
     *     @OA\Parameter(name="per_page", in="query", @OA\Schema(type="integer")),
     *     @OA\Response(response=200, description="List of transactions"),
     *     @OA\Response(response=500, description="Server error")
     * )
     */
     public function index(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $perPage = $request->input('per_page', 5);
            $page = $request->input('page', 1);

            $cacheKey = "poy_transactions_page_{$page}_per_{$perPage}";
            $cacheSeconds = env('POY_CACHE_SECONDS', 3);

            $data = Cache::remember($cacheKey, $cacheSeconds, function () use ($perPage) {
                return DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->orderBy('CREATEDAT', 'desc')
                    ->paginate($perPage);
            });

            return response()->json([
                'current_page'  => $data->currentPage(),
                'per_page'      => $data->perPage(),
                'total'         => $data->total(),
                'from'          => $data->firstItem(),
                'to'            => $data->lastItem(),
                'data'          => $data->items(),
                'next_page_url' => $data->nextPageUrl(),
                'prev_page_url' => $data->previousPageUrl(),
            ]);
        }, $request);
    }


/**
 * @OA\Get(
 *     path="/api/trolley-transactions/count",
 *     tags={"PoyTransaction"},
 *     summary="Get total bobbin count in a trolley",
 *     @OA\Parameter(
 *         name="trolley_no",
 *         in="query",
 *         required=true,
 *         @OA\Schema(type="string")
 *     ),
 *     @OA\Response(response=200, description="Total bobbin in trolley"),
 *     @OA\Response(response=500, description="Server error")
 * )
 */
public function count(Request $request)
{
    return $this->logRequestResponse(function () use ($request) {

        $trolleyNo = strtoupper(trim($request->query('trolley_no', '')));

        if (empty($trolleyNo)) {
            return response()->json([
                'success' => false,
                'message' => 'trolley_no wajib diisi',
                'total'   => 0
            ], 422);
        }

        $count = DB::connection('oracle')
            ->table('XMF_TX_POY')
            ->whereRaw('TRIM(TROLLYNO) = ?', [$trolleyNo])
            ->where('STATUSBOBIN', 1)
            ->count();

        return response()->json([
            'success'    => true,
            'trolley_no' => $trolleyNo,
            'total'      => $count
        ]);

    }, $request);
}
   private function safeInsertWithRetry(callable $callback, int $maxRetries = 2, int $delayMs = 100)
    {
        $attempt = 0;
        while (true) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                $message = $e->getMessage();
                if (
                    stripos($message, 'ORA-03113') !== false ||
                    stripos($message, 'ORA-03114') !== false ||
                    stripos($message, 'ORA-12541') !== false ||
                    stripos($message, 'could not find driver') !== false
                ) {
                    if ($attempt < $maxRetries) {
                        $attempt++;
                        usleep($delayMs * 1000);
                        Log::warning("DB insert retry attempt {$attempt}", ['error' => $message]);
                        continue;
                    }
                }
                throw $e;
            }
        }
    }


/**
 * @OA\Get(
 *     path="/api/trolley-transactions/trolleys",
 *     tags={"PoyTransaction"},
 *     summary="Get tracking trolley data",
 *     description="Menampilkan data trolley berdasarkan nomor trolley, termasuk informasi GRADE, MOCKNO, dan MERGE.",
 *     @OA\Parameter(
 *         name="trolley_no",
 *         in="query",
 *         required=true,
 *         description="Nomor trolley yang ingin diperiksa",
 *         @OA\Schema(type="string", example="0T000000001")
 *     ),
 *     @OA\Response(response=200, description="Data trolley ditemukan"),
 *     @OA\Response(response=422, description="Validation error"),
 *     @OA\Response(response=500, description="Server error")
 * )
 */
    public function getTrackingTrolley(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $trolleyNo = strtoupper(trim($request->query('trolley_no', '')));

            if ($trolleyNo === '') {
                return response()->json([
                    'error'   => 'Validation error',
                    'details' => [
                        'trolley_no' => ['Nomor trolley wajib diisi']
                    ]
                ], 422);
            }

            $cleanTrolleyNo = str_replace(' ', '', $trolleyNo);

            $cacheKey = 'tracking_trolley_' . $cleanTrolleyNo;

            if ($cached = Cache::get($cacheKey)) {
                return response()->json($cached, 200);
            }

            $sql = "
                SELECT
                    TROLLYNO AS TROLLYNO,
                    GRADE    AS GRADE,
                    MOCKNO   AS MOCKNO,
                    MERGE    AS MERGE
                FROM XMF_TX_POY
                WHERE TROLLYNO = :trolleyno
                  AND TROLLYNO NOT LIKE '%-%'
                  AND GRADE NOT LIKE '%-%'
                  AND ROWNUM = 1
            ";

            $trolleyDetail = DB::connection('oracle')
                ->selectOne($sql, [
                    'trolleyno' => $cleanTrolleyNo
                ]);

            if (!$trolleyDetail) {
                $fallbackSql = "
                    SELECT
                        TROLLYNO AS TROLLYNO,
                        GRADE    AS GRADE,
                        MOCKNO   AS MOCKNO,
                        MERGE    AS MERGE
                    FROM XMF_TX_POY
                    WHERE TROLLYNO LIKE :liketrolley
                      AND ROWNUM <= 1
                ";

                $trolleyDetail = DB::connection('oracle')
                    ->selectOne($fallbackSql, [
                        'liketrolley' => "%{$cleanTrolleyNo}%"
                    ]);
            }

            if ($trolleyDetail) {
                $response = [
                    'status' => 'success',
                    'data' => [
            'TROLLYNO' => strtoupper(data_get($trolleyDetail, 'trollyno', data_get($trolleyDetail, 'TROLLYNO'))),
            'GRADE'    => strtoupper(data_get($trolleyDetail, 'grade', data_get($trolleyDetail, 'GRADE'))),
            'MOCKNO'   => data_get($trolleyDetail, 'mockno', data_get($trolleyDetail, 'MOCKNO')),
            'MERGE'    => data_get($trolleyDetail, 'merge', data_get($trolleyDetail, 'MERGE')),
                    ]
                ];
            } else {
                $response = [
                    'status'  => 'empty',
                    'message' => "Trolley {$trolleyNo} tidak ditemukan.",
                    'data'    => null
                ];
            }

            Cache::put($cacheKey, $response, now()->addMinutes(1));

            return response()->json($response, 200);
        }, $request);
    }


/**
 * @OA\Post(
 *     path="/api/trolley-transaction-baru",
 *     operationId="storeFastKeren",
 *     tags={"PoyTransaction"},
 *     summary="Insert new Packing Data for POY",
 *     description="Scan dan insert data trolley POY",
 *
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\MediaType(
 *             mediaType="application/x-www-form-urlencoded",
 *             @OA\Schema(
 *                 required={"tracking_trolley_no","qty","grade","bobbin"},
 *
 *                 @OA\Property(
 *                     property="tracking_trolley_no",
 *                     type="string",
 *                     example="0T000000001"
 *                 ),
 *
 *                 @OA\Property(
 *                     property="qty",
 *                     type="integer",
 *                     example=6
 *                 ),
 *
 *                 @OA\Property(
 *                     property="grade",
 *                     type="string",
 *                     enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}
 *                 ),
 *
 *                 @OA\Property(
 *                     property="bobbin",
 *                     type="string",
 *                     example="436690142101535402"
 *                 ),
 *
 *                 @OA\Property(
 *                     property="prob",
 *                     type="string",
 *                     nullable=true,
 *                     example="Broken Filament"
 *                 )
 *             )
 *         )
 *     ),
 *
 *     @OA\Response(
 *         response=200,
 *         description="Success"
 *     ),
 *
 *     @OA\Response(
 *         response=422,
 *         description="Validation Error"
 *     )
 * )
 */
public function storefastkeren(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

            /*
             * Supaya aman:
             * - Flutter baru kirim tracking_trolley_no
             * - Flutter lama yang masih kirim tracking_box_no tetap diterima
             */
            if (!$request->has('tracking_trolley_no') && $request->has('tracking_box_no')) {
                $request->merge([
                    'tracking_trolley_no' => $request->input('tracking_box_no')
                ]);
            }

            $validated = $request->validate([
                'tracking_trolley_no' => [
                    'required',
                    'string',
                    'regex:/^[0-9]T[0-9]{9}$/'
                ],

                'qty' => [
                    'required',
                    'integer',
                    'min:6',
                    'max:24'
                ],

                'grade' => [
                    'required',
                    'string',
                    'in:AL,AM,AE,A,WS,SS,CL,CB,JL'
                ],
'bobbin' => [
    'required',
    'string',
    'regex:/^[0-9]{18,19}$/'
],

                'prob' => [
                    'nullable',
                    'string'
                ],

            ], [
                'tracking_trolley_no.required' =>
                    '❌ Tracking Trolley wajib diisi',

                'tracking_trolley_no.regex' =>
                    '❌ Format Tracking Trolley tidak sesuai',

                'qty.required' =>
                    '❌ Qty wajib diisi',

                'qty.integer' =>
                    '❌ Qty harus angka',

                'qty.min' =>
                    '❌ Qty minimal 6',

                'qty.max' =>
                    '❌ Qty maksimal 24',

                'grade.required' =>
                    '❌ Grade wajib diisi',

                'bobbin.required' =>
                    '❌ Bobbin wajib diisi',

'bobbin.regex' =>
    '❌ Bobbin harus 18 atau 19 digit',
            ]);

$trackingTrolley = strtoupper(trim($validated['tracking_trolley_no']));
$qty = (int) $validated['qty'];
$grade = strtoupper(trim($validated['grade']));
$bobbin = strtoupper(trim($validated['bobbin']));
$prob = trim($validated['prob'] ?? '0');

if (
    in_array($grade, $gradeNeedProb)
    &&
    ($prob == '' || $prob == '0')
) {
    return response()->json([
        'success' => false,
        'message' => '❌ Reason wajib diisi untuk grade ini'
    ], 422);
}

/*
|--------------------------------------------------------------------------
| Parsing Bobbin
|--------------------------------------------------------------------------
*/

$bobbinLength = strlen($bobbin);

if ($bobbinLength == 18) {

            $merge    = substr($bobbin, 0, 5);
            $sys      = substr($bobbin, 5, 3);
            $position = substr($bobbin, 8, 2);
            $jdate    = substr($bobbin, 13, 3);
            $doff     = substr($bobbin, 16, 2);

} elseif ($bobbinLength == 19) {

    $merge    = substr($bobbin, 0, 6);
    $sys      = substr($bobbin, 6, 3);
    $position = substr($bobbin, 9, 2);
    $jdate    = substr($bobbin, 14, 3);
    $doff     = substr($bobbin, 17, 2);

} else {

    return response()->json([
        'success' => false,
        'message' => '❌ Format Bobbin tidak valid'
    ], 422);

}

DB::connection('oracle')->beginTransaction();

try {

    // =====================================
    // CEK DUPLICATE
    // =====================================

    $duplicate = DB::connection('oracle')
        ->table('XMF_TX_POY')
        ->where('BOBINNO', $bobbin)
        ->exists();

    if ($duplicate) {

        DB::connection('oracle')->rollBack();

        return response()->json([
            'success' => false,
            'message' => '❌ Bobbin sudah pernah discan'
        ], 422);
    }

    // =====================================
    // AMBIL INFO TROLLEY
    // =====================================

    $boxInfo = DB::connection('oracle')
        ->table('XMF_TX_POY')
        ->where('TROLLYNO', $trackingTrolley)
        ->where('STATUSBOBIN', 1)
        ->selectRaw('COUNT(1) CNT, MAX(MERGE) MERGE')
        ->first();

    $existingCount = (int) ($boxInfo->cnt ?? 0);
    $existingMerge = $boxInfo->merge ?? null;

    // =====================================
    // CEK PENUH
    // =====================================

    if ($existingCount >= $qty) {

        DB::connection('oracle')->rollBack();

        return response()->json([
            'success' => false,
            'message' => "📦 Trolley penuh ({$existingCount}/{$qty})"
        ], 422);
    }

    // =====================================
    // CEK MERGE
    // =====================================

    if (
        $existingMerge !== null &&
        $existingMerge !== $merge
    ) {

        DB::connection('oracle')->rollBack();

        return response()->json([
            'success' => false,
            'message' => '❌ Merge berbeda'
        ], 422);
    }

    // =====================================
    // INSERT
    // =====================================

DB::connection('oracle')
    ->table('XMF_TX_POY')
    ->insert([
        'TROLLYNO'     => $trackingTrolley,
        'BOBINNO'      => (string) $bobbin, // Paksa cast murni ke string sebelum insert
        'MERGE'        => $merge,
        'SYS'          => $sys,
        'POSITION'     => $position,
        'JDATE'        => $jdate,
        'DOFF'         => $doff,
        'GRADE'        => $grade,
        'REASON'       => in_array($grade, $gradeNeedProb) ? $prob : '0',
        'MOCKNO'       => $qty,
        'STATUSBOBIN'  => 1,
        'TRANSFERDATE' => strtoupper(date('d-M-y')),
        'CREATEDAT'    => now(),
        'MODIFIEDAT'   => now(),
    ]);

    DB::connection('oracle')->commit();

    return response()->json([
        'success' => true,
        'message' => '✅ Insert sukses',
        'tracking_trolley_no' => $trackingTrolley,
        'bobbin' => $bobbin,
        'merge' => $merge,
        'used' => $existingCount + 1,
        'capacity' => $qty,
        'remaining' => $qty - ($existingCount + 1)
    ]);

}
   catch (\Exception $e) {

     DB::connection('oracle')->rollBack();
     return response()->json([
        'success' => false,
        'message' => '❌ Error : '.$e->getMessage()
        ], 500);
        }
        }, $request);
    }


/**
 * @OA\Post(
 *     path="/api/trolley-transaction",
 *     operationId="storeFastTrolley",
 *     tags={"PoyTransaction"},
 *     summary="Insert new Packing Data for POY",
 *     description="Scan dan insert data trolley POY",
 *
 *     @OA\RequestBody(
 *         required=true,
 *         @OA\MediaType(
 *             mediaType="application/x-www-form-urlencoded",
 *             @OA\Schema(
 *                 required={"tracking_trolley_no","qty","grade","bobbin"},
 *
 *                 @OA\Property(
 *                     property="tracking_trolley_no",
 *                     type="string",
 *                     example="0T000000001"
 *                 ),
 *
 *                 @OA\Property(
 *                     property="qty",
 *                     type="integer",
 *                     example=6
 *                 ),
 *
 *                 @OA\Property(
 *                     property="grade",
 *                     type="string",
 *                     enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}
 *                 ),
 *
 *                 @OA\Property(
 *                     property="bobbin",
 *                     type="string",
 *                     example="436690142101535402"
 *                 ),
 *
 *                 @OA\Property(
 *                     property="prob",
 *                     type="string",
 *                     nullable=true,
 *                     example="Broken Filament"
 *                 ),
 *             )
 *         )
 *     ),
 *
 *     @OA\Response(
 *         response=200,
 *         description="Success"
 *     ),
 *
 *     @OA\Response(
 *         response=422,
 *         description="Validation Error"
 *     )
 * )
 */
    public function storefastbaru(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

            /*
             * Supaya aman:
             * - Flutter baru kirim tracking_trolley_no
             * - Flutter lama yang masih kirim tracking_box_no tetap diterima
             */
            if (!$request->has('tracking_trolley_no') && $request->has('tracking_box_no')) {
                $request->merge([
                    'tracking_trolley_no' => $request->input('tracking_box_no')
                ]);
            }

            $validated = $request->validate([
                'tracking_trolley_no' => [
                    'required',
                    'string',
                    'regex:/^[0-9]T[0-9]{9}$/'
                ],

                'qty' => [
                    'required',
                    'integer',
                    'min:6',
                    'max:24'
                ],

                'grade' => [
                    'required',
                    'string',
                    'in:AL,AM,AE,A,WS,SS,CL,CB,JL'
                ],

                'bobbin' => [
                    'required',
                    'string',
                    'size:18'
                ],

                'prob' => [
                    'nullable',
                    'string'
                ],

            ], [
                'tracking_trolley_no.required' =>
                    '❌ Tracking Trolley wajib diisi',

                'tracking_trolley_no.regex' =>
                    '❌ Format Tracking Trolley tidak sesuai',

                'qty.required' =>
                    '❌ Qty wajib diisi',

                'qty.integer' =>
                    '❌ Qty harus angka',

                'qty.min' =>
                    '❌ Qty minimal 6',

                'qty.max' =>
                    '❌ Qty maksimal 24',

                'grade.required' =>
                    '❌ Grade wajib diisi',

                'bobbin.required' =>
                    '❌ Bobbin wajib diisi',

                'bobbin.size' =>
                    '❌ Bobbin harus 18 digit',
            ]);

            $trackingTrolley = strtoupper(trim($validated['tracking_trolley_no']));
            $qty = (int) $validated['qty'];
            $grade = strtoupper(trim($validated['grade']));
            $bobbin = strtoupper(trim($validated['bobbin']));
            $prob = trim($validated['prob'] ?? '0');

            if (
                in_array($grade, $gradeNeedProb)
                &&
                ($prob == '' || $prob == '0')
            ) {
                return response()->json([
                    'success' => false,
                    'message' => '❌ Reason wajib diisi untuk grade ini'
                ], 422);
            }

            $merge    = substr($bobbin, 0, 5);
            $sys      = substr($bobbin, 5, 3);
            $position = substr($bobbin, 8, 2);
            $jdate    = substr($bobbin, 13, 3);
            $doff     = substr($bobbin, 16, 2);

            DB::connection('oracle')->beginTransaction();

          try {

        // =====================================
       // CEK DUPLICATE
       // =====================================

        $duplicate = DB::connection('oracle')
         ->table('XMF_TX_POY')
         ->where('BOBINNO', $bobbin)
         ->exists();

      if ($duplicate) {

         DB::connection('oracle')->rollBack();

         return response()->json([
        'success' => false,
        'message' => '❌ Bobbin sudah pernah discan'
       ], 422);
     }

    // =====================================
    // AMBIL INFO TROLLEY SEKALI SAJA
    // =====================================

   $boxInfo = DB::connection('oracle')
       ->table('XMF_TX_POY')
       ->where('TROLLYNO', $trackingTrolley)
       ->where('STATUSBOBIN', 1)
       ->selectRaw('COUNT(1) CNT, MAX(MERGE) MERGE')
       ->first();

  $existingCount = (int) ($boxInfo->cnt ?? 0);
  $existingMerge = $boxInfo->merge ?? null;

    // =====================================
    // CEK FULL
    // =====================================

    if ($existingCount >= $qty) {

        DB::connection('oracle')->rollBack();

        return response()->json([
            'success' => false,
            'message' => "📦 Trolley penuh ({$existingCount}/{$qty})"
        ], 422);
    }

    // =====================================
    // CEK MERGE
    // =====================================

    if (
        $existingMerge !== null
        &&
        $existingMerge !== $merge
    ) {

        DB::connection('oracle')->rollBack();

        return response()->json([
            'success' => false,
            'message' => '❌ Merge berbeda'
        ], 422);
    }

    // =====================================
    // INSERT
    // =====================================

    DB::connection('oracle')
        ->table('XMF_TX_POY')
        ->insert([
            'TROLLYNO'     => $trackingTrolley,
            'BOBINNO'      => $bobbin,
            'MERGE'        => $merge,
            'SYS'          => $sys,
            'POSITION'     => $position,
            'JDATE'        => $jdate,
            'DOFF'         => $doff,
            'GRADE'        => $grade,
            'REASON'       => in_array($grade, $gradeNeedProb)
                ? $prob
                : '0',
            'MOCKNO'       => $qty,
            'STATUSBOBIN'  => 1,
            'TRANSFERDATE' => strtoupper(date('d-M-y')),
            'CREATEDAT'    => now(),
            'MODIFIEDAT'   => now(),
        ]);

    DB::connection('oracle')->commit();

    return response()->json([
        'success' => true,
        'message' => '✅ Insert sukses',
        'tracking_trolley_no' => $trackingTrolley,
        'bobbin' => $bobbin,
        'merge' => $merge,
        'used' => $existingCount + 1,
        'capacity' => $qty,
        'remaining' => $qty - ($existingCount + 1)
    ]);

}
   catch (\Exception $e) {

     DB::connection('oracle')->rollBack();
     return response()->json([
        'success' => false,
        'message' => '❌ Error : '.$e->getMessage()
        ], 500);
        }
        }, $request);
    }
}




