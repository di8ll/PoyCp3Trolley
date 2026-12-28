<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class POYTrolleyCp3Controller extends Controller
{
    // =====================================================
    // KONFIGURASI MERGE
    //
    //   Bobbin WAJIB 19 digit angka -> MERGE 6 digit (digit 1-6)
    //
    // ⚠️ Pastikan kolom XMF_TX_POY.MERGE di Oracle minimal VARCHAR2(6).
    // =====================================================
    private const BOBBIN_LEN = 19;
    private const MERGE_LEN  = 6;

    // =====================================================
    // CACHE AMAN
    //
    // Error "Unable to create lockable file ... storage/framework/cache"
    // terjadi kalau Laravel tidak bisa menulis file cache (permission
    // folder storage, antivirus, disk penuh, dll).
    //
    // Cache hanya optimasi, BUKAN bagian wajib dari proses scan. Jadi
    // semua akses cache dibungkus try/catch: kalau gagal cukup dicatat
    // di log, request tetap jalan normal.
    // =====================================================
    private function cacheGet(string $key)
    {
        try {
            return Cache::get($key);
        } catch (\Throwable $e) {
            $this->logCacheFailure('get', $key, $e);
            return null;
        }
    }

    private function cachePut(string $key, $value, $ttl): void
    {
        try {
            Cache::put($key, $value, $ttl);
        } catch (\Throwable $e) {
            $this->logCacheFailure('put', $key, $e);
        }
    }

    private function cacheForget(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (\Throwable $e) {
            $this->logCacheFailure('forget', $key, $e);
        }
    }

    private function cacheRemember(string $key, $ttl, callable $callback)
    {
        try {
            return Cache::remember($key, $ttl, $callback);
        } catch (\Throwable $e) {
            $this->logCacheFailure('remember', $key, $e);
            // Cache bermasalah -> langsung ambil data dari sumber aslinya.
            return $callback();
        }
    }

    private function logCacheFailure(string $op, string $key, \Throwable $e): void
    {
        Log::warning('CACHE FAILED [' . $op . ']', [
            'rid'     => request()->attributes->get('rid'),
            'key'     => $key,
            'message' => $e->getMessage(),
        ]);
    }

    // =====================================================
    // LOGGING WRAPPER
    // Satu request scan = SATU baris log hasil:
    //   SCAN OK [INSERT] / SCAN OK [UPDATE] -> sukses
    //   SCAN REJECTED [KODE]        -> ditolak (alasan di KODE)
    //   VALIDATION FAILED           -> input tidak lengkap/salah
    //   SERVER ERROR                -> error server / database
    //   SLOW REQUEST                -> request >= 1000 ms (peringatan)
    //   CACHE FAILED [op]           -> cache gagal (tidak fatal)
    // =====================================================
    private function logRequestResponse(callable $func, Request $request)
    {
        $rid = substr(bin2hex(random_bytes(4)), 0, 8);
        $request->attributes->set('rid', $rid);
        $request->attributes->set('t0', microtime(true));

        $ep = $request->route() ? $request->route()->getActionMethod() : 'unknown';

        $context = [
            'rid'    => $rid,
            'ep'     => $ep,
            'method' => $request->method(),
            'uri'    => $request->fullUrl(),
            'ip'     => $request->ip(),
            'input'  => $request->only([
                'tracking_trolley_no', 'tracking_box_no', 'trolley_no',
                'qty', 'grade', 'prob', 'bobbin',
            ]),
        ];

        try {
            $resp = $func();

            $ms = $this->elapsedMs($request);
            if ($ms !== null && $ms >= 1000) {
                Log::warning('SLOW REQUEST', [
                    'rid'    => $rid,
                    'ep'     => $ep,
                    'status' => method_exists($resp, 'getStatusCode') ? $resp->getStatusCode() : null,
                    'ms'     => $ms,
                    'input'  => $context['input'],
                ]);
            }

            return $resp;

        } catch (ValidationException $ve) {
            $this->safeRollback();

            $errors = $ve->errors();
            $firstMessages = [];
            foreach ($errors as $field => $msgs) {
                foreach ($msgs as $m) {
                    $firstMessages[] = $m;
                }
            }
            $combinedMessage = !empty($firstMessages)
                ? implode(' | ', $firstMessages)
                : '❌ Data tidak valid';

            Log::warning('VALIDATION FAILED', array_merge($context, [
                'errors' => $errors,
                'ms'     => $this->elapsedMs($request),
            ]));

            return response()->json([
                'success' => false,
                'error'   => 'Validation error',
                'message' => $combinedMessage,
                'details' => $errors,
            ], 422);

        } catch (\Throwable $e) {
            $this->safeRollback();

            Log::error('SERVER ERROR', array_merge($context, [
                'exception' => get_class($e),
                'message'   => $e->getMessage(),
                'file'      => $e->getFile() . ':' . $e->getLine(),
                'ms'        => $this->elapsedMs($request),
                'trace'     => $e->getTraceAsString(),
            ]));

            return response()->json([
                'success' => false,
                'error'   => 'Server error',
                'message' => '❌ Server error: ' . $e->getMessage(),
                'details' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Lama proses request (milidetik) sejak logRequestResponse dimulai.
     */
    private function elapsedMs(?Request $request = null): ?int
    {
        $request = $request ?? request();
        $t0 = $request->attributes->get('t0');

        return $t0 ? (int) round((microtime(true) - $t0) * 1000) : null;
    }

    private function safeRollback(): void
    {
        try {
            $conn = DB::connection('oracle');
            if ($conn->transactionLevel() > 0) {
                $conn->rollBack();
            }
        } catch (\Throwable $ignore) {
            //
        }
    }

    /**
     * Bandingkan merge trolley yang sudah ada dengan merge bobbin baru.
     *
     * Dibandingkan sepanjang merge yang PALING PENDEK, supaya data lama
     * yang sempat tersimpan 5 digit ('43484') tetap dianggap sama dengan
     * bobbin 19 digit yang merge-nya 6 digit ('434840').
     */
    private function mergeMatches(string $existing, string $incoming): bool
    {
        $existing = trim($existing);
        $incoming = trim($incoming);

        if ($existing === '' || $incoming === '') {
            return true;
        }

        $len = min(strlen($existing), strlen($incoming));

        return substr($existing, 0, $len) === substr($incoming, 0, $len);
    }

    /**
     * ENDNO: angka 2 digit (posisi 11, index 0) 01-12 diganti abjad A-L
     * (01=A, 02=B, 03=C, ... 12=L). Di luar 01-12 -> null.
     */
    private function endNoToLetter(string $digits): ?string
    {
        $n = (int) $digits;

        return ($n >= 1 && $n <= 12) ? chr(64 + $n) : null;
    }

    // =====================================================
    // DOWNGRADE (bobbin yang sudah discan sticker dulu)
    //
    // Controller scan sticker downgrade (AdvancePoycp3Controller::store)
    // menyimpan bobbin dengan TROLLYNO dan BOXNO kosong (di Oracle '' = NULL).
    // Bobbin seperti ini BELUM masuk trolley/box, jadi saat scan trolley
    // harus di-UPDATE (isi TROLLYNO), bukan ditolak sebagai duplikat.
    //
    // Bobbin yang BOXNO-nya sudah terisi dianggap sudah masuk box,
    // jadi tetap ditolak sebagai duplikat.
    // =====================================================

    /**
     * Ambil nilai kolom dari row Oracle (nama kolom bisa huruf besar/kecil),
     * dikembalikan uppercase + trim.
     */
    private function rowValue($row, string $col): string
    {
        return strtoupper(trim((string) ($row->{strtoupper($col)} ?? $row->{strtolower($col)} ?? '')));
    }

    /**
     * Bobbin hasil downgrade yang belum masuk trolley maupun box.
     */
    private function isPendingDowngrade($row): bool
    {
        return $this->rowValue($row, 'TROLLYNO') === ''
            && $this->rowValue($row, 'BOXNO') === '';
    }

    /**
     * Reason dari downgrade dipertahankan. Kalau kosong / '0',
     * pakai reason dari input scan trolley.
     */
    private function resolveDowngradeReason($row, string $fallback): string
    {
        $r = trim((string) ($row->REASON ?? $row->reason ?? ''));

        return ($r !== '' && $r !== '0') ? $r : $fallback;
    }

    /**
     * Log alasan penolakan + kembalikan response 422.
     * 'code' = kode mesin (untuk FE), 'message' = teks untuk user.
     */
    private function reject(string $code, string $message, array $ctx = [])
    {
        Log::warning("SCAN REJECTED [{$code}]", array_merge($ctx, [
            'message' => $message,
            'ms'      => $this->elapsedMs(),
        ]));

        return response()->json([
            'success' => false,
            'code'    => $code,
            'message' => $message,
        ], 422);
    }

    /**
     * Key cache tracking-trolley, dipakai bersama oleh
     * getTrackingTrolley() (menyimpan) dan storefastbaru() (membersihkan).
     */
    private function trackingTrolleyCacheKey(string $trolleyNo): string
    {
        return 'tracking_trolley_' . $trolleyNo;
    }

    /**
     * Key marker sesi trolley (dibagi oleh SEMUA device karena disimpan
     * di server). Sengaja BEDA dari key cache tracking di atas.
     */
    private function sessionKey(string $trolleyNo): string
    {
        return 'poy_trolley_session_' . str_replace(' ', '', strtoupper(trim($trolleyNo)));
    }

    /**
     * @OA\Get(
     *     path="/api/trolley-transactions-cp3/test-connection",
     *     tags={"PoyTransactionBaru"},
     *     summary="Test connection to POY Transactions API",
     *     @OA\Response(response=200, description="Connection successful"),
     *     @OA\Response(response=500, description="Connection failed")
     * )
     */
    public function testConnection(Request $request)
    {
        try {
            return response()->json([
                'status'  => 'success',
                'message' => 'API connection successful',
                'code'    => 200,
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'status'  => 'error',
                'message' => 'API connection failed: ' . $e->getMessage(),
                'code'    => 500,
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * @OA\Get(
     *     path="/api/trolley-transactions-cp3/merge",
     *     tags={"PoyTransactionBaru"},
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
                    'message' => '❌ trolley_no wajib diisi'
                ], 422);
            }

            // MAX(MERGE) supaya kalau ada campuran 5/6 digit (data lama),
            // yang dikembalikan yang paling panjang.
            $merge = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('TROLLYNO', $trolleyNo)
                ->where('STATUSBOBIN', 1)
                ->selectRaw('MAX(MERGE) AS MERGE')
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
     *     path="/api/trolley-transactions-cp3",
     *     tags={"PoyTransactionBaru"},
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

            $data = $this->cacheRemember($cacheKey, $cacheSeconds, function () use ($perPage) {
                return DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->orderBy('CREATEDAT', 'desc')
                    ->paginate($perPage);
            });

            return response()->json([
                'success'       => true,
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
     *     path="/api/trolley-transactions-cp3/count",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get total bobbin count in a trolley",
     *     @OA\Parameter(name="trolley_no", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Total bobbin in trolley"),
     *     @OA\Response(response=500, description="Server error")
     * )
     *
     * ⚠️ PENTING: endpoint ini SENGAJA tidak pakai cache sama sekali.
     * Flutter memakainya sebagai sumber kebenaran untuk cek apakah trolley
     * yang ditandai "sesi ditinggalkan" sebenarnya sudah kosong di DB.
     * JANGAN tambahkan cache di sini.
     */
    public function count(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {

            $trolleyNo = strtoupper(trim($request->query('trolley_no', '')));

            if (empty($trolleyNo)) {
                return response()->json([
                    'success' => false,
                    'message' => '❌ trolley_no wajib diisi',
                    'total'   => 0
                ], 422);
            }

            $count = DB::connection('oracle')
                ->table('XMF_TX_POY')
                ->where('TROLLYNO', $trolleyNo)
                ->where('STATUSBOBIN', 1)
                ->count();

            return response()->json([
                'success'    => true,
                'trolley_no' => $trolleyNo,
                'total'      => $count
            ]);

        }, $request);
    }

    // =====================================================
    // SESSION TROLLEY (dipakai bersama oleh SEMUA device)
    //
    // Marker sesi per trolley disimpan di cache server (bukan di HP).
    // Kalau device A mengakhiri sesi di tengah jalan (menekan
    // "Ya, Akhiri" sebelum trolley penuh), trolley itu ditandai
    // abandoned untuk SEMUA device, sampai datanya dibersihkan
    // (count = 0) dan FE memanggil /session/finish lewat "Cek Ulang".
    //
    // Marker disimpan LANGSUNG lewat Cache (bukan cachePut/cacheGet
    // yang menelan error), supaya kegagalan cache tidak diam-diam
    // mematikan guard: error akan tercatat di log sebagai SERVER ERROR.
    //
    // CATATAN: CACHE_DRIVER harus yang dibagi antar request
    // (file / redis / database), BUKAN 'array'. Karena pernah ada error
    // "Unable to create lockable file", disarankan database atau redis.
    // =====================================================

    /**
     * @OA\Get(
     *     path="/api/trolley-transactions-cp3/session",
     *     tags={"PoyTransactionBaru"},
     *     summary="Cek marker sesi sebuah trolley",
     *     @OA\Parameter(name="trolley_no", in="query", required=true, @OA\Schema(type="string")),
     *     @OA\Response(response=200, description="Status sesi trolley")
     * )
     */
    public function getSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $trolleyNo = strtoupper(trim((string) $request->query('trolley_no', '')));

            $s = $trolleyNo !== '' ? Cache::get($this->sessionKey($trolleyNo)) : null;

            return response()->json([
                'success'     => true,
                'exists'      => $s !== null,
                'abandoned'   => (bool) ($s['abandoned'] ?? false),
                'has_partial' => (bool) ($s['has_partial'] ?? false),
            ])->withHeaders(['Cache-Control' => 'no-store']);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/trolley-transactions-cp3/session",
     *     tags={"PoyTransactionBaru"},
     *     summary="Tandai sesi trolley sedang aktif",
     *     @OA\Response(response=200, description="Sesi ditandai")
     * )
     */
    public function markSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $v = $request->validate([
                'trolley_no'  => 'required|string',
                'session_id'  => 'required|string',
                'has_partial' => 'nullable',
            ]);

            $trolleyNo  = strtoupper(trim($v['trolley_no']));
            $hasPartial = filter_var($request->input('has_partial', false), FILTER_VALIDATE_BOOLEAN);
            $key        = $this->sessionKey($trolleyNo);

            $s = Cache::get($key);

            // Trolley yang sudah ditandai abandoned TIDAK boleh ditimpa
            // sampai dibersihkan lewat /session/finish.
            if ($s && !empty($s['abandoned'])) {
                return response()->json(['success' => true, 'abandoned' => true]);
            }

            Cache::put($key, [
                'session_id'  => $v['session_id'],
                // has_partial tidak boleh turun dari true ke false oleh
                // device lain yang sekadar membuka trolley yang sama.
                'has_partial' => $hasPartial || !empty($s['has_partial']),
                'abandoned'   => false,
                'updated_at'  => now()->toDateTimeString(),
            ], now()->addDays(7));

            return response()->json(['success' => true, 'abandoned' => false]);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/trolley-transactions-cp3/session/end",
     *     tags={"PoyTransactionBaru"},
     *     summary="Akhiri sesi trolley secara eksplisit (user menekan 'Ya, Akhiri')",
     *     @OA\Response(response=200, description="Sesi diakhiri")
     * )
     */
    public function endSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $trolleyNo = strtoupper(trim((string) $request->input('trolley_no', '')));

            if ($trolleyNo === '') {
                return response()->json(['success' => true, 'abandoned' => false]);
            }

            $key = $this->sessionKey($trolleyNo);
            $s   = Cache::get($key);

            // Hanya trolley yang sudah punya data parsial (sudah ada scan)
            // yang ditandai abandoned. Kalau belum ada scan sama sekali,
            // tidak ada yang perlu diblokir.
            if ($s && !empty($s['has_partial'])) {
                $s['abandoned']  = true;
                $s['updated_at'] = now()->toDateTimeString();

                Cache::put($key, $s, now()->addDays(7));

                return response()->json(['success' => true, 'abandoned' => true]);
            }

            Cache::forget($key);

            return response()->json(['success' => true, 'abandoned' => false]);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/trolley-transactions-cp3/session/finish",
     *     tags={"PoyTransactionBaru"},
     *     summary="Bersihkan marker sesi trolley (trolley penuh / data sudah dibersihkan)",
     *     @OA\Response(response=200, description="Marker dibersihkan")
     * )
     */
    public function finishSession(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $trolleyNo = strtoupper(trim((string) $request->input('trolley_no', '')));

            if ($trolleyNo !== '') {
                Cache::forget($this->sessionKey($trolleyNo));
            }

            return response()->json(['success' => true]);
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
                        Log::warning("DB insert retry attempt {$attempt}", [
                            'rid'   => request()->attributes->get('rid'),
                            'error' => $message,
                        ]);
                        continue;
                    }
                }
                throw $e;
            }
        }
    }

    /**
     * @OA\Get(
     *     path="/api/trolley-transactions-cp3/trolleys",
     *     tags={"PoyTransactionBaru"},
     *     summary="Get tracking trolley data",
     *     @OA\Parameter(name="trolley_no", in="query", required=true, @OA\Schema(type="string", example="0T000000001")),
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
                    'success' => false,
                    'error'   => 'Validation error',
                    'message' => '❌ Nomor trolley wajib diisi',
                    'details' => [
                        'trolley_no' => ['Nomor trolley wajib diisi']
                    ]
                ], 422);
            }

            $cleanTrolleyNo = str_replace(' ', '', $trolleyNo);

            $cacheKey = $this->trackingTrolleyCacheKey($cleanTrolleyNo);

            if ($cached = $this->cacheGet($cacheKey)) {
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

                // Awalan saja (tanpa % di depan) supaya bisa memakai index.
                $trolleyDetail = DB::connection('oracle')
                    ->selectOne($fallbackSql, [
                        'liketrolley' => "{$cleanTrolleyNo}%"
                    ]);
            }

            if ($trolleyDetail) {
                $rawMerge = data_get($trolleyDetail, 'merge', data_get($trolleyDetail, 'MERGE'));

                $response = [
                    'status' => 'success',
                    'success' => true,
                    'data' => [
                        'TROLLYNO' => strtoupper(data_get($trolleyDetail, 'trollyno', data_get($trolleyDetail, 'TROLLYNO'))),
                        'GRADE'    => strtoupper(data_get($trolleyDetail, 'grade', data_get($trolleyDetail, 'GRADE'))),
                        'MOCKNO'   => data_get($trolleyDetail, 'mockno', data_get($trolleyDetail, 'MOCKNO')),
                        'MERGE'    => $rawMerge !== null ? trim((string) $rawMerge) : null,
                    ]
                ];
            } else {
                $response = [
                    'status'  => 'empty',
                    'success' => false,
                    'message' => "❌ Trolley {$trolleyNo} tidak ditemukan.",
                    'data'    => null
                ];
            }

            // TTL 5 detik: cache tidak tahu kalau baris dihapus langsung
            // lewat DB, jadi jangan dibiarkan lama. Kalau cache gagal
            // ditulis, abaikan saja (data tetap dikembalikan normal).
            $this->cachePut($cacheKey, $response, now()->addSeconds(5));

            return response()->json($response, 200);
        }, $request);
    }

    /**
     * @OA\Post(
     *     path="/api/trolley-transactions-cp3",
     *     operationId="storeFastttTrolley",
     *     tags={"PoyTransactionBaru"},
     *     summary="Insert new Packing Data for POY",
     *     description="Scan dan insert data trolley POY. Bobbin wajib 19 digit angka (MERGE 6 digit). Bobbin hasil downgrade (TROLLYNO & BOXNO kosong) di-UPDATE, bukan ditolak.",
     *     @OA\RequestBody(
     *         required=true,
     *         @OA\MediaType(
     *             mediaType="application/x-www-form-urlencoded",
     *             @OA\Schema(
     *                 required={"tracking_trolley_no","qty","grade","bobbin"},
     *                 @OA\Property(property="tracking_trolley_no", type="string", example="0T000000001"),
     *                 @OA\Property(property="qty", type="integer", example=6),
     *                 @OA\Property(property="grade", type="string", enum={"AL","AM","AE","A","WS","SS","CL","CB","JL"}),
     *                 @OA\Property(property="bobbin", type="string", description="19 digit angka", example="4348400160507618403"),
     *                 @OA\Property(property="prob", type="string", nullable=true, example="Broken Filament"),
     *             )
     *         )
     *     ),
     *     @OA\Response(response=200, description="Success"),
     *     @OA\Response(response=422, description="Validation Error")
     * )
     *
     * Logika:
     *  1) Bobbin belum ada di tabel                          -> INSERT baru
     *  2) Bobbin ada, TROLLYNO & BOXNO NULL (hasil downgrade) -> UPDATE (isi TROLLYNO, MOCKNO, dll)
     *     - grade harus sama dengan grade downgrade, kalau beda -> GRADE_MISMATCH_DOWNGRADE
     *  3) Bobbin ada, sudah punya TROLLYNO / BOXNO           -> ditolak (DUPLICATE)
     *
     * ENDNO (posisi 11, 2 digit, 01-12 -> A-L) ikut disimpan saat INSERT / UPDATE.
     */
    public function storefastbaru(Request $request)
    {
        return $this->logRequestResponse(function () use ($request) {
            $gradeNeedProb = ['SS', 'JL', 'CL', 'CB', 'WS'];

            if (!$request->has('tracking_trolley_no') && $request->has('tracking_box_no')) {
                $request->merge([
                    'tracking_trolley_no' => $request->input('tracking_box_no')
                ]);
            }

            $validated = $request->validate([
                'tracking_trolley_no' => ['required', 'string', 'regex:/^[0-9]T[0-9]{9}$/'],
                'qty'                  => ['required', 'integer', 'min:6', 'max:24'],
                'grade'                => ['required', 'string', 'in:AL,AM,AE,A,WS,SS,CL,CB,JL'],
                'bobbin'               => ['required', 'string', 'regex:/^\s*[0-9]{19}\s*$/'],
                'prob'                 => ['nullable', 'string'],
            ], [
                'tracking_trolley_no.required' => '❌ Tracking Trolley wajib diisi',
                'tracking_trolley_no.regex'    => '❌ Format Tracking Trolley tidak sesuai',
                'qty.required' => '❌ Qty wajib diisi',
                'qty.integer'  => '❌ Qty harus angka',
                'qty.min'      => '❌ Qty minimal 6',
                'qty.max'      => '❌ Qty maksimal 24',
                'grade.required'   => '❌ Grade wajib diisi',
                'bobbin.required'  => '❌ Bobbin wajib diisi',
                'bobbin.regex'     => '❌ Bobbin harus tepat 19 digit angka',
            ]);

            $trackingTrolley = strtoupper(trim($validated['tracking_trolley_no']));
            $qty = (int) $validated['qty'];
            $grade = strtoupper(trim($validated['grade']));

            // bersihkan karakter siluman dari scanner (spasi, \r, \n, dll)
            $bobbin = strtoupper(trim($validated['bobbin']));
            $bobbin = preg_replace('/[^A-Z0-9]/', '', $bobbin);

            $prob = trim($validated['prob'] ?? '0');

            $bobbinLength = strlen($bobbin);

            // Konteks log: ikut ke baris log hasil request ini
            $ctx = [
                'rid'     => $request->attributes->get('rid'),
                'ep'      => 'storefastbaru',
                'bobbin'  => $bobbin,
                'len'     => $bobbinLength,
                'trolley' => $trackingTrolley,
                'grade'   => $grade,
                'qty'     => $qty,
            ];

            // -------------------------------------------------
            // Validasi ketat bobbin: 19 digit, HANYA angka
            // -------------------------------------------------
            if ($bobbinLength !== self::BOBBIN_LEN) {
                return $this->reject(
                    'BOBBIN_LENGTH',
                    "❌ Bobbin harus 19 digit (diterima {$bobbinLength} digit: '{$bobbin}')",
                    $ctx
                );
            }

            if (!ctype_digit($bobbin)) {
                return $this->reject(
                    'BOBBIN_FORMAT',
                    "❌ Bobbin hanya boleh berisi angka: '{$bobbin}'",
                    $ctx
                );
            }

            // -------------------------------------------------
            // Parsing bobbin 19 digit (index mulai 0)
            //   0-5   : merge    (6)
            //   6-8   : sys      (3)
            //   9-10  : position (2)
            //   11-12 : endno    (2) -> 01-12 diganti abjad A-L
            //   13    : tidak dipakai
            //   14-16 : jdate    (3)
            //   17-18 : doff     (2)
            // -------------------------------------------------
            $mergeLen = self::MERGE_LEN;
            $merge    = substr($bobbin, 0, 6);
            $sys      = substr($bobbin, 6, 3);
            $position = substr($bobbin, 9, 2);
            $endNo    = $this->endNoToLetter(substr($bobbin, 11, 2));
            $jdate    = substr($bobbin, 14, 3);
            $doff     = substr($bobbin, 17, 2);

            $ctx += [
                'merge'    => $merge,
                'sys'      => $sys,
                'position' => $position,
                'endno'    => $endNo,
                'jdate'    => $jdate,
                'doff'     => $doff,
            ];

            if (strlen($merge) !== $mergeLen || $merge === '000000') {
                return $this->reject(
                    'MERGE_INVALID',
                    "❌ MERGE tidak valid: '{$merge}'",
                    $ctx
                );
            }

            // jdate = hari ke-N dalam tahun (001-366)
            $jdateInt = (int) $jdate;
            if ($jdateInt < 1 || $jdateInt > 366) {
                return $this->reject(
                    'JDATE_INVALID',
                    "❌ JDATE tidak valid: '{$jdate}' (harus 001-366)",
                    $ctx
                );
            }

            if ((int) $position < 1) {
                return $this->reject(
                    'POSITION_INVALID',
                    "❌ Position tidak valid: '{$position}'",
                    $ctx
                );
            }

            if ((int) $doff < 1) {
                return $this->reject(
                    'DOFF_INVALID',
                    "❌ Doff tidak valid: '{$doff}'",
                    $ctx
                );
            }

            // CATATAN: scan trolley TIDAK mewajibkan reason (tidak ada REASON_REQUIRED).
            // Reason dari input (kalau ada) disimpan apa adanya, dan untuk bobbin
            // downgrade reason bawaan downgrade dipertahankan.

            DB::connection('oracle')->beginTransaction();

            try {
                // =====================================
                // CEK HOLD (prioritas tertinggi)
                // Hanya HOLD_FLAG = 'Y' yang menolak.
                // Setelah RELEASE flag menjadi 'N' sehingga lolos.
                // =====================================
                $hold = DB::connection('oracle')
                    ->table('XMF_ADVBAR_POY')
                    ->select('HOLD_BY')
                    ->where('HOLD_FLAG', 'Y')
                    ->where('MERGE', $merge)
                    ->where('SYS', $sys)
                    ->where('POSITION', $position)
                    ->where('JDATE', $jdate)
                    ->where('DOFF', $doff)
                    ->first();

                if ($hold) {
                    $holdBy = strtoupper(trim($hold->HOLD_BY ?? $hold->hold_by ?? 'UNKNOWN'));

                    DB::connection('oracle')->rollBack();

                    return $this->reject(
                        'HOLD',
                        "❌ Bobbin ini sedang di-HOLD oleh {$holdBy}, tidak bisa discan.",
                        $ctx + ['hold_by' => $holdBy]
                    );
                }

                // =====================================
                // CEK BOBBIN SUDAH ADA / DOWNGRADE
                //
                //  - Belum ada                       -> INSERT
                //  - Ada, TROLLYNO & BOXNO kosong    -> bobbin hasil downgrade, UPDATE
                //  - Ada, sudah punya trolley / box  -> DUPLICATE
                // =====================================
                $existing = DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('BOBINNO', $bobbin)
                    ->lockForUpdate()
                    ->first();

                $pendingDowngrade = false;
                $downgradeReason  = null;

                if ($existing) {
                    if ($this->isPendingDowngrade($existing)) {
                        $downgradeGrade = $this->rowValue($existing, 'GRADE');

                        // Grade saat scan trolley harus sama dengan grade downgrade
                        if ($downgradeGrade !== '' && $downgradeGrade !== $grade) {
                            DB::connection('oracle')->rollBack();

                            return $this->reject(
                                'GRADE_MISMATCH_DOWNGRADE',
                                "❌ Downgrade Oleh PC/QC (downgrade: {$downgradeGrade}, dipilih: {$grade}). Pilih grade {$downgradeGrade}",
                                $ctx + ['downgrade_grade' => $downgradeGrade]
                            );
                        }

                        $pendingDowngrade = true;

                        // Reason dari downgrade dipertahankan
                        $downgradeReason = $this->resolveDowngradeReason(
                            $existing,
                            in_array($grade, $gradeNeedProb) ? $prob : '0'
                        );
                    } else {
                        DB::connection('oracle')->rollBack();
                        return $this->reject('DUPLICATE', '❌ Bobbin sudah pernah discan', $ctx);
                    }
                }

                $boxInfo = DB::connection('oracle')
                    ->table('XMF_TX_POY')
                    ->where('TROLLYNO', $trackingTrolley)
                    ->where('STATUSBOBIN', 1)
                    ->selectRaw('COUNT(1) CNT, MAX(MERGE) MERGE')
                    ->first();

                $existingCount = (int) ($boxInfo->cnt ?? 0);
                $existingMerge = $boxInfo->merge ?? null;

                if ($existingCount >= $qty) {
                    DB::connection('oracle')->rollBack();
                    return $this->reject(
                        'TROLLEY_FULL',
                        "📦 Trolley penuh ({$existingCount}/{$qty})",
                        $ctx + ['count' => $existingCount]
                    );
                }

                if ($existingMerge !== null && !$this->mergeMatches((string) $existingMerge, $merge)) {
                    DB::connection('oracle')->rollBack();
                    return $this->reject(
                        'MERGE_MISMATCH',
                        "❌ Merge berbeda (trolley sudah punya merge '" . trim($existingMerge) . "', bobbin ini merge '{$merge}')",
                        $ctx + ['trolley_merge' => trim($existingMerge), 'bobbin_merge' => $merge]
                    );
                }

                if ($pendingDowngrade) {
                    // UPDATE baris downgrade: isi data trolley. Grade, merge, sys,
                    // position, jdate, doff dari downgrade tidak diubah.
                    DB::connection('oracle')
                        ->table('XMF_TX_POY')
                        ->where('BOBINNO', $bobbin)
                        ->update([
                            'TROLLYNO'     => $trackingTrolley,
                            'ENDNO'        => $endNo,
                            'REASON'       => $downgradeReason,
                            'MOCKNO'       => $qty,
                            'STATUSBOBIN'  => 1,
                            'TRANSFERDATE' => strtoupper(date('d-M-y')),
                            'MODIFIEDAT'   => now(),
                        ]);
                } else {
                    DB::connection('oracle')
                        ->table('XMF_TX_POY')
                        ->insert([
                            'TROLLYNO'     => $trackingTrolley,
                            'BOBINNO'      => $bobbin,
                            'MERGE'        => $merge,           // selalu 6 digit
                            'SYS'          => $sys,
                            'POSITION'     => $position,
                            'ENDNO'        => $endNo,           // A-L dari posisi 11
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
                }

                DB::connection('oracle')->commit();

            } catch (\Throwable $e) {
                // Error di sini = error DATABASE (sebelum/saat commit),
                // data belum tersimpan -> aman dibalas 500.
                $this->safeRollback();

                Log::error('SERVER ERROR', $ctx + [
                    'exception' => get_class($e),
                    'message'   => $e->getMessage(),
                    'file'      => $e->getFile() . ':' . $e->getLine(),
                    'ms'        => $this->elapsedMs(),
                    'trace'     => $e->getTraceAsString(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => '❌ Error: ' . $e->getMessage()
                ], 500);
            }

            // =================================================
            // SETELAH COMMIT — data SUDAH tersimpan di Oracle.
            //
            // Bagian ini sengaja DI LUAR try/catch di atas. Dulu
            // Cache::forget() ada di dalam try: kalau cache error
            // (mis. "Unable to create lockable file"), response jadi
            // 500 padahal bobbin sudah masuk -> operator melihat
            // "Error" lalu scan ulang -> "Bobbin sudah pernah discan".
            // cacheForget() tidak pernah melempar exception.
            // =================================================
            $this->cacheForget($this->trackingTrolleyCacheKey($trackingTrolley));

            Log::info($pendingDowngrade ? 'SCAN OK [UPDATE]' : 'SCAN OK [INSERT]', $ctx + [
                'count_before' => $existingCount,
                'downgrade'    => $pendingDowngrade,
                'ms'           => $this->elapsedMs(),
            ]);

            return response()->json([
                'success' => true,
                'action'    => $pendingDowngrade ? 'update' : 'insert',
                'downgrade' => $pendingDowngrade,
                'message' => $pendingDowngrade
                    ? '✅ Bobbin downgrade masuk ke trolley'
                    : '✅ Insert sukses',
                'tracking_trolley_no' => $trackingTrolley,
                'bobbin' => $bobbin,
                'bobbin_length' => $bobbinLength,
                'merge' => $merge,
                'merge_length' => $mergeLen,
                'used' => $existingCount + 1,
                'capacity' => $qty,
                'remaining' => $qty - ($existingCount + 1)
            ]);
        }, $request);
    }
}