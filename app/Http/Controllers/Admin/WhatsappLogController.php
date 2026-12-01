<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PpdbPeriod;
use App\Models\WhatsappLog;
use App\Services\PeriodContext;
use App\Services\WhatsappDisplayStatusService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class WhatsappLogController extends Controller
{
    public function __construct(
        protected PeriodContext $periodContext
    ) {
    }

    public function index(Request $request): View
    {
        /*
         * ---------------------------------------------------------
         * 1. Periode SPMB.
         * ---------------------------------------------------------
         */
        $periods = PpdbPeriod::query()
            ->whereNull('archived_at')
            ->orderByDesc('year_start')
            ->get();

        $selectedPeriod = $this->periodContext
            ->resolveAdminPeriod($request);

        /*
         * ---------------------------------------------------------
         * 2. Status log yang tersedia.
         * ---------------------------------------------------------
         */
        $statuses = [
            'PENDING' => 'Menunggu',
            'SUCCESS' => 'Berhasil',
            'FAILED' => 'Gagal',
        ];

        /*
         * ---------------------------------------------------------
         * 3. Query utama.
         * ---------------------------------------------------------
         */
        $query = WhatsappLog::query()
            ->with([
                'registration:id,period_id,registration_number,full_name,whatsapp',
            ]);

        /*
         * Log yang tidak memiliki registration tetap boleh tampil.
         *
         * Jika periode dipilih:
         * - log terkait registration pada periode tersebut tampil;
         * - log tanpa registration tidak ikut karena tidak dapat
         *   dipastikan periodenya.
         */
        if ($selectedPeriod) {
            $query->whereHas(
                'registration',
                fn ($registrationQuery) =>
                    $registrationQuery->where(
                        'period_id',
                        $selectedPeriod->id
                    )
            );
        } else {
            /*
             * Tidak ada periode sama sekali berarti belum ada
             * konteks SPMB yang bisa ditampilkan.
             */
            $query->whereRaw('1 = 0');
        }

        /*
         * ---------------------------------------------------------
         * 4. Pencarian.
         * ---------------------------------------------------------
         *
         * Bisa mencari:
         * - nomor WhatsApp tujuan,
         * - nomor pendaftaran,
         * - nama calon siswa,
         * - provider message ID.
         */
        if ($request->filled('q')) {
            $keyword = trim(
                (string) $request->input('q')
            );

            $query->where(function ($subQuery) use ($keyword) {
                $subQuery
                    ->where(
                        'phone',
                        'like',
                        "%{$keyword}%"
                    )
                    ->orWhere(
                        'provider_message_id',
                        'like',
                        "%{$keyword}%"
                    )
                    ->orWhereHas(
                        'registration',
                        function ($registrationQuery) use ($keyword) {
                            $registrationQuery
                                ->where(
                                    'registration_number',
                                    'like',
                                    "%{$keyword}%"
                                )
                                ->orWhere(
                                    'full_name',
                                    'like',
                                    "%{$keyword}%"
                                )
                                ->orWhere(
                                    'whatsapp',
                                    'like',
                                    "%{$keyword}%"
                                );
                        }
                    );
            });
        }

        /*
         * ---------------------------------------------------------
         * 5. Filter status.
         * ---------------------------------------------------------
         */
        if (
            $request->filled('status')
            && array_key_exists(
                (string) $request->input('status'),
                $statuses
            )
        ) {
            $query->where(
                'status',
                $request->input('status')
            );
        }

        /*
         * ---------------------------------------------------------
         * 6. Filter jenis pesan.
         * ---------------------------------------------------------
         */
        if ($request->filled('message_type')) {
            $query->where(
                'message_type',
                $request->input('message_type')
            );
        }

        /*
         * ---------------------------------------------------------
         * 7. Daftar jenis pesan untuk filter.
         * ---------------------------------------------------------
         */
        $messageTypes = WhatsappLog::query()
            ->whereNotNull('message_type')
            ->where('message_type', '!=', '');

        if ($selectedPeriod) {
            $messageTypes->whereHas(
                'registration',
                fn ($registrationQuery) =>
                    $registrationQuery->where(
                        'period_id',
                        $selectedPeriod->id
                    )
            );
        } else {
            $messageTypes->whereRaw('1 = 0');
        }

        $messageTypes = $messageTypes
            ->distinct()
            ->orderBy('message_type')
            ->pluck('message_type');

        /*
         * ---------------------------------------------------------
         * 8. Ringkasan status.
         * ---------------------------------------------------------
         */
        $summaryQuery = WhatsappLog::query();

        if ($selectedPeriod) {
            $summaryQuery->whereHas(
                'registration',
                fn ($registrationQuery) =>
                    $registrationQuery->where(
                        'period_id',
                        $selectedPeriod->id
                    )
            );
        } else {
            $summaryQuery->whereRaw('1 = 0');
        }

        $counts = (clone $summaryQuery)->selectRaw('COUNT(*) AS total, COUNT(CASE WHEN status = ? THEN 1 END) AS pending, COUNT(CASE WHEN status = ? THEN 1 END) AS success, COUNT(CASE WHEN status = ? THEN 1 END) AS failed', ['PENDING', 'SUCCESS', 'FAILED'])->first();
        $summary = [
            'total' => (int) $counts->total,
            'pending' => (int) $counts->pending,
            'success' => (int) $counts->success,
            'failed' => (int) $counts->failed,
        ];

        $displayResolver = app(WhatsappDisplayStatusService::class);
        $displayStatuses = WhatsappDisplayStatusService::LABELS;
        $displayNow = now();
        $displaySummary = array_fill_keys(array_keys($displayStatuses), 0);
        $displayColumns = [
            'id', 'provider', 'status', 'provider_message_id',
            'attempt_count', 'outbound_state', 'outbound_started_at',
            'outbound_retryable', 'delivery_status',
        ];

        $displayFilter = $request->input('display_status');
        $hasDisplayFilter = is_string($displayFilter) && array_key_exists($displayFilter, $displayStatuses);
        $scan = (clone $summaryQuery)->select($displayColumns);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 15;
        $offset = ($page - 1) * $perPage;
        $matchingTotal = 0;
        $pageIds = [];
        $displayStatusById = [];

        if ($hasDisplayFilter) {
            $membership = (clone $query)->withoutEagerLoads()->select('whatsapp_logs.id');
            $scan->leftJoinSub($membership, 'filter_matches', function ($join) {
                $join->on('whatsapp_logs.id', '=', 'filter_matches.id');
            });
            $scan->select(array_map(fn ($column) => 'whatsapp_logs.' . $column, $displayColumns));
            $scan->selectRaw('CASE WHEN filter_matches.id IS NULL THEN 0 ELSE 1 END AS filter_match');
        }

        foreach ($scan->orderByDesc('whatsapp_logs.id')->cursor() as $item) {
            $code = $displayResolver->resolve($item, $displayNow);
            $displaySummary[$code]++;
            if ($hasDisplayFilter && (int) $item->filter_match === 1 && $code === $displayFilter) {
                if ($matchingTotal >= $offset && count($pageIds) < $perPage) {
                    $pageIds[] = $item->id;
                    $displayStatusById[$item->id] = $code;
                }
                $matchingTotal++;
            }
        }

        if ($hasDisplayFilter) {
            $items = $query->whereIntegerInRaw('whatsapp_logs.id', $pageIds)->latest('whatsapp_logs.id')->get();
            $logs = new LengthAwarePaginator($items, $matchingTotal, $perPage, $page, [
                'path' => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
            ]);
            $logs->withQueryString();
        } else {
            $logs = $query->latest('id')->paginate($perPage)->withQueryString();
            foreach ($logs as $log) {
                $displayStatusById[$log->id] = $displayResolver->resolve($log, $displayNow);
            }
        }

        return view('admin.whatsapp-logs.index', [
            'displayStatuses' => $displayStatuses,
            'displaySummary' => $displaySummary,
            'displayStatusById' => $displayStatusById,
            'periods' => $periods,
            'selectedPeriod' => $selectedPeriod,
            'statuses' => $statuses,
            'messageTypes' => $messageTypes,
            'summary' => $summary,
            'logs' => $logs,
        ]);
    }
}