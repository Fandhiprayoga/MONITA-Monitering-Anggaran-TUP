<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Session;
use App\Services\GoogleSheetService;
use App\Services\PencairanService;
use App\Services\PencairanSubmissionSettings;
use App\Services\PencairanSlaService;
use App\Models\Bank;
use App\Models\JenisPenghasilan;
use App\Models\PencairanHistory;
use App\Models\PencairanPengajuan;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;

class PencairanController extends Controller
{
    public function pengajuan(Request $request)
    {
        return $this->listing($request, 'Pengajuan Pencairan Anggaran', 'pengajuan');
    }

    public function form(Request $request, string $jenis)
    {
        $actor = ['role' => $request->session()->get('user_data.role', $request->session()->get('user_role'))];
        if (!app(PencairanSubmissionSettings::class)->allowed($actor)) {
            return response()->view('main.pencairan.submission-closed', [], 403);
        }
        $kodePp = trim((string) Session::get('user_data.kode_pp', ''));
        $canChooseUnit = Session::get('user_data.role', Session::get('user_role')) === 'admin';
        abort_if(!$canChooseUnit && $kodePp === '', 403, 'Unit akun belum tersedia. Silakan login kembali.');
        $activeTw = (int) ceil(now()->month / 3);
        $unitOptions = [];
        $unitError = null;
        if ($canChooseUnit) {
            try {
                $unitOptions = app(PencairanService::class)->submissionUnits();
            } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
                $unitError = $exception->getMessage();
            }
        }
        $drkOptions = [];
        $drkError = null;
        try {
            if ($kodePp !== '' && (!$canChooseUnit || array_key_exists(strtoupper($kodePp), $unitOptions))) {
                $drkOptions = app(PencairanService::class)->drkOptionsForPeriod($kodePp, $activeTw, now()->year);
            }
        } catch (\Exception $exception) {
            report($exception);
            $drkError = 'Gagal memuat DRK dan saldo anggaran. Silakan muat ulang halaman atau hubungi administrator.';
        }

        return view('main.pencairan.form', [
            'jenis'     => $jenis,
            'jenisNama' => ucfirst($jenis),
            'jenisPenghasilanOptions' => $this->jenisPenghasilanOptions($jenis),
            'bankOptions' => $this->bankOptions($jenis),
            'activeTw' => $activeTw,
            'drkOptions' => $drkOptions,
            'drkError' => $drkError,
            'canChooseUnit' => $canChooseUnit,
            'unitOptions' => $unitOptions,
            'unitError' => $unitError,
            'selectedUnit' => strtoupper($kodePp),
            'selectedUnitName' => $unitOptions[strtoupper($kodePp)] ?? Session::get('user_data.nama_pp'),
        ]);
    }

    public function drkOptions(Request $request)
    {
        $service = app(PencairanService::class);
        $actor = $service->actor($request);
        $data = $request->validate(['unit_kode_pp' => 'required|string|max:100']);
        $unit = $service->submissionUnit($actor, $data['unit_kode_pp']);
        try {
            $options = $service->drkOptionsForPeriod(
                $unit['kode_pp'], (int) ceil(now()->month / 3), now()->year
            );
        } catch (\Throwable $exception) {
            report($exception);
            abort(503, 'Gagal memuat DRK dan saldo anggaran. Silakan coba kembali.');
        }
        return response()->json(['options' => $options]);
    }

    public function verifikasi(Request $request)
    {
        $this->requireAdmin();

        return $this->listing($request, 'Verifikasi Pengajuan', 'verifikasi');
    }

    public function transaksi(Request $request, string $jenis)
    {
        $this->requireAdmin();

        return $this->listing($request, 'Transaksi '.ucfirst($jenis), 'transaksi', $jenis);
    }

    public function monitoringSla(Request $request, PencairanSlaService $slaService)
    {
        $this->requireAdmin();
        $filters = $request->validate([
            'tahap' => ['nullable', 'in:verifikasi,transaksi'],
            'jenis' => ['nullable', 'in:imprestfund,beban,honor'],
            'status_sla' => ['nullable', 'in:aman,mendekati,terlambat,data_missing'],
            'q' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'in:10,25,50,100'],
        ]);
        $records = PencairanPengajuan::query()
            ->whereIn('status', ['submitted', 'verified'])
            ->orderByRaw("CASE WHEN status = 'submitted' THEN last_submitted_at ELSE verified_at END")
            ->orderBy('id')
            ->get();

        $measured = $records->map(function (PencairanPengajuan $pengajuan) use ($slaService) {
            $pengajuan->setAttribute('sla_measurement', $slaService->measure($pengajuan));
            return $pengajuan;
        });
        $summary = [
            'total' => $measured->count(),
            'aman' => $measured->where('sla_measurement.status', 'aman')->count(),
            'mendekati' => $measured->where('sla_measurement.status', 'mendekati')->count(),
            'terlambat' => $measured->where('sla_measurement.status', 'terlambat')->count(),
            'data_missing' => $measured->where('sla_measurement.status', 'data_missing')->count(),
        ];
        $filtered = $measured
            ->when($filters['tahap'] ?? null, fn ($items, $stage) => $items->filter(
                fn (PencairanPengajuan $item) => $item->sla_measurement['stage'] === $stage
            ))
            ->when($filters['jenis'] ?? null, fn ($items, $jenis) => $items->where('jenis', $jenis))
            ->when($filters['status_sla'] ?? null, fn ($items, $status) => $items->filter(
                fn (PencairanPengajuan $item) => $item->sla_measurement['status'] === $status
            ))
            ->when(isset($filters['q']) && trim($filters['q']) !== '', function ($items) use ($filters) {
                $term = mb_strtolower(trim($filters['q']));
                return $items->filter(fn (PencairanPengajuan $item) =>
                    str_contains(mb_strtolower((string) $item->nomor_pengajuan), $term)
                    || str_contains(mb_strtolower((string) $item->uraian_pengajuan), $term)
                    || str_contains(mb_strtolower((string) $item->nama_pp), $term)
                    || str_contains(mb_strtolower((string) $item->kode_pp), $term)
                );
            })
            ->values();
        $perPage = (int) ($filters['per_page'] ?? 25);
        $items = new LengthAwarePaginator(
            $filtered->forPage(LengthAwarePaginator::resolveCurrentPage(), $perPage)->values(),
            $filtered->count(),
            $perPage,
            LengthAwarePaginator::resolveCurrentPage(),
            ['path' => $request->url(), 'query' => $request->query()]
        );

        return view('main.pencairan.sla', [
            'items' => $items,
            'filters' => $filters,
            'summary' => $summary,
            'activeMenu' => 'sla',
        ]);
    }

    public function history(Request $request)
    {
        $this->requireAdmin();
        $filters = $request->validate([
            'start_date' => ['nullable', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('start_date') ? ['after_or_equal:start_date'] : [])],
            'action' => ['nullable', 'in:verify,complete'],
            'jenis' => ['nullable', 'in:imprestfund,beban,honor'],
            'pp' => ['nullable', 'string', 'max:100'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $query = PencairanHistory::query()->with(['pengajuan.completion'])
            ->whereIn('action', ['verify', 'complete']);
        if (!empty($filters['start_date'])) {
            $query->where('created_at', '>=', CarbonImmutable::parse($filters['start_date'])->startOfDay());
        }
        if (!empty($filters['end_date'])) {
            $query->where('created_at', '<', CarbonImmutable::parse($filters['end_date'])->startOfDay()->addDay());
        }
        if (!empty($filters['action'])) {
            $query->where('action', $filters['action']);
        }
        $query->whereHas('pengajuan', function ($pengajuan) use ($filters) {
            if (!empty($filters['jenis'])) {
                $pengajuan->where('jenis', $filters['jenis']);
            }
            if (!empty($filters['pp'])) {
                $pengajuan->where('kode_pp', strtoupper(trim($filters['pp'])));
            }
            if (isset($filters['q']) && trim($filters['q']) !== '') {
                $term = '%'.trim($filters['q']).'%';
                $pengajuan->where(fn ($q) => $q->where('nomor_pengajuan', 'like', $term)
                    ->orWhere('uraian_pengajuan', 'like', $term));
            }
        });
        $query->orderByDesc('created_at')->orderByDesc('id');
        $perPage = $this->listingPageSize($request);
        $items = $perPage === 'all'
            ? $query->paginate(max(1, (clone $query)->count()), ['*'], 'page', 1)
            : $query->paginate((int) $perPage);
        $unitOptions = PencairanPengajuan::query()
            ->whereHas('histories', fn ($history) => $history->whereIn('action', ['verify', 'complete']))
            ->select('kode_pp', 'nama_pp')->distinct()->orderBy('kode_pp')->pluck('nama_pp', 'kode_pp');

        return view('main.pencairan.history', [
            'items' => $items->withQueryString(), 'perPage' => $perPage,
            'filters' => $filters, 'unitOptions' => $unitOptions, 'activeMenu' => 'history',
        ]);
    }

    private function listing(Request $request, string $title, string $mode, ?string $jenis = null)
    {
        $actor = app(PencairanService::class)->actor($request);
        $query = PencairanPengajuan::forActor($actor);
        $allowedStatuses = match ($mode) {
            'verifikasi' => ['submitted', 'returned', 'cancelled'],
            'transaksi' => ['verified', 'completed'],
            default => ['draft', 'submitted', 'returned', 'verified', 'completed', 'cancelled'],
        };
        $tab = $mode === 'pengajuan'
            ? (in_array($request->query('tab'), ['aktif', 'nonaktif', 'semua'], true) ? $request->query('tab') : 'aktif')
            : null;
        if ($tab) {
            if ($tab !== 'semua') {
                $allowedStatuses = array_values(array_intersect(
                    $allowedStatuses,
                    $tab === 'nonaktif' ? PencairanPengajuan::STATUS_NONAKTIF : PencairanPengajuan::STATUS_AKTIF
                ));
            }
        }
        $query->whereIn('status', $allowedStatuses);
        if ($jenis) { $query->where('jenis', $jenis); }
        if (!$jenis && in_array($request->jenis, ['imprestfund', 'beban', 'honor'], true)) { $query->where('jenis', $request->jenis); }
        $coverage = $mode === 'pengajuan'
            ? $request->validate(['cakupan' => ['nullable', 'in:masuk,dashboard,proses']])['cakupan'] ?? null
            : null;
        if ($coverage === 'masuk') {
            $query->withoutDummy()->whereNotNull('first_submitted_at')->where('status', '!=', 'draft');
        } elseif ($coverage === 'dashboard') {
            $query->withoutDummy()->whereIn('status', ['submitted', 'verified', 'completed', 'returned']);
        } elseif ($coverage === 'proses') {
            $query->withoutDummy()->whereIn('status', ['submitted', 'verified']);
        }
        $defaultStatus = $mode === 'verifikasi' ? 'submitted' : ($mode === 'transaksi' ? 'verified' : '');
        $status = $request->query('status', $defaultStatus);
        if (in_array($status, $allowedStatuses, true)) { $query->where('status', $status); }
        if ($request->filled('tahun') && preg_match('/^\d{4}$/', (string) $request->tahun)) { $query->where('tahun_anggaran', $request->tahun); }
        if (in_array((string) $request->tw, ['1', '2', '3', '4'], true)) { $query->where('triwulan', $request->tw); }
        if ($request->filled('q')) {
            $term = '%'.mb_substr((string) $request->q, 0, 100).'%';
            $query->where(fn ($q) => $q->where('nomor_pengajuan', 'like', $term)->orWhere('uraian_pengajuan', 'like', $term));
        }
        if ($actor['role'] === 'admin' && $request->filled('pp')) { $query->where('kode_pp', strtoupper(trim((string) $request->pp))); }
        $mode === 'verifikasi' ? $query->orderBy('last_submitted_at') : $query->latest('updated_at');
        $view = $mode === 'transaksi' ? 'main.pencairan.transaksi.'.$jenis : 'main.pencairan.pengajuan';
        $perPage = $this->listingPageSize($request);
        $items = $perPage === 'all'
            ? $query->paginate(max(1, (clone $query)->count()), ['*'], 'page', 1)
            : $query->paginate((int) $perPage);

        return view($view, ['items' => $items->withQueryString(), 'perPage' => $perPage,
            'submissionOpen' => $mode === 'pengajuan' ? app(PencairanSubmissionSettings::class)->isOpen() : true,
            'submissionAdmin' => $actor['role'] === 'admin',
            'title' => $title, 'mode' => $mode, 'tab' => $tab,
            'statusFilter' => $status, 'allowedStatuses' => $allowedStatuses]);
    }

    private function listingPageSize(Request $request): string
    {
        if ($request->query->has('per_page')) {
            $data = $request->validate([
                'per_page' => ['required', 'string', \Illuminate\Validation\Rule::in(['10', '50', '100', 'all'])],
            ]);
            $request->session()->put('pencairan.per_page', $data['per_page']);
        }
        $perPage = $request->session()->get(
            'pencairan.per_page', $request->session()->pull('pencairan.pengajuan.per_page', '10')
        );
        $request->session()->put('pencairan.per_page', $perPage);

        return $perPage;
    }

    public function show(Request $request, PencairanPengajuan $pengajuan)
    {
        $actor = app(PencairanService::class)->authorize($request, $pengajuan);
        $pengajuan->load([$pengajuan->jenis.'Details', 'histories', 'revisions', 'completion.attachments']);
        $pending = PencairanPengajuan::where('kode_pp', $pengajuan->kode_pp)
            ->where('drk_source_id', $pengajuan->drk_source_id)->where('tahun_anggaran', $pengajuan->tahun_anggaran)
            ->where('triwulan', $pengajuan->triwulan)->whereIn('status', ['submitted', 'verified', 'completed'])->sum('total_bruto');
        $displayRows = $pengajuan->detailRows();
        if ($pengajuan->jenis === 'imprestfund') {
            $displayRows = $pengajuan->imprestfundDetails->map(function ($detail) {
                $row = $detail->raw_data;
                $row['subtotal'] = $detail->subtotal_efektif === null ? 'Belum dihitung'
                    : \App\Services\PencairanDecimal::format($detail->subtotal_efektif);
                return $row;
            })->all();
        }
        $jenisPphByCode = [];
        if ($pengajuan->jenis === 'honor' && ($pengajuan->status === 'verified'
            || ($pengajuan->status === 'completed' && $actor['role'] === 'admin'))) {
            $jenisPphByCode = JenisPenghasilan::query()->get(['kode_jenis', 'nama_jenis_pph'])
                ->mapWithKeys(fn (JenisPenghasilan $jenis) => [strtoupper(trim($jenis->kode_jenis)) => $jenis->nama_jenis_pph])
                ->all();
        }
        $headerSnapshot = $pengajuan->header_snapshot ?? [];
        $kodePpSheet = trim((string) ($headerSnapshot['kode_pp_sheet'] ?? ''));
        if ($kodePpSheet === '' && $pengajuan->drk_source_id) {
            try {
                $options = app(GoogleSheetService::class)->getPencairanDrkOptions(
                    $pengajuan->kode_pp, $pengajuan->triwulan, $pengajuan->tahun_anggaran
                );
                foreach ($options as $option) {
                    if (($option['id'] ?? null) === $pengajuan->drk_source_id
                        && ($option['kode_pp'] ?? null) === $pengajuan->kode_pp) {
                        $kodePpSheet = trim((string) ($option['kode_pp_sheet'] ?? ''));
                        break;
                    }
                }
            } catch (\Throwable $exception) {
                report($exception);
            }
        }
        unset($headerSnapshot['kode_pp'], $headerSnapshot['kode_pp_sheet']);
        if ($kodePpSheet !== '') {
            $headerSnapshot = ['kode_pp' => $kodePpSheet] + $headerSnapshot;
        }
        $simkugData = [
            'kode_akun' => $headerSnapshot['kode_akun'] ?? '',
            'nama_akun' => $headerSnapshot['nama_akun'] ?? '',
            'dc' => $pengajuan->simkug_data['dc'] ?? '',
            'keterangan' => $pengajuan->uraian_pengajuan ?? '',
            'nilai' => \App\Services\PencairanDecimal::format($pengajuan->total_bruto),
            'kode_pp' => $headerSnapshot['kode_pp'] ?? '',
            'nama_pp' => $headerSnapshot['nama_pp'] ?? $pengajuan->nama_pp,
            'kode_drk' => $headerSnapshot['kode_drk'] ?? '',
            'nama_drk' => $headerSnapshot['uraian_drk'] ?? '',
        ];
        $submissionAllowed = app(PencairanSubmissionSettings::class)->allowed($actor);
        return view('main.pencairan.show', compact('pengajuan', 'actor', 'pending', 'displayRows', 'headerSnapshot', 'simkugData', 'jenisPphByCode', 'submissionAllowed')
            + $this->detailNavigation($request, $pengajuan));
    }

    public function edit(Request $request, PencairanPengajuan $pengajuan)
    {
        $service = app(PencairanService::class);
        $actor = $service->authorize($request, $pengajuan);
        if (!app(PencairanSubmissionSettings::class)->allowed($actor)) {
            return response()->view('main.pencairan.submission-closed', [], 403);
        }
        $adminStatusEdit = $actor['role'] === 'admin' && in_array($pengajuan->status, ['submitted', 'verified', 'completed'], true);
        $canEdit = $adminStatusEdit
            || (in_array($pengajuan->status, ['draft', 'returned'], true)
                && ($actor['role'] === 'admin' || ($actor['kode_pp'] !== '' && $pengajuan->kode_pp === $actor['kode_pp'])));
        abort_unless($canEdit, 403);
        $options = []; $error = null;
        try { $options = $service->drkOptionsForPeriod($pengajuan->kode_pp, $pengajuan->triwulan, $pengajuan->tahun_anggaran); }
        catch (\Throwable $e) { report($e); $error = 'Gagal memuat DRK dan saldo. Draft tetap dapat disimpan; submit memerlukan data sumber terkini.'; }
        return view('main.pencairan.form', ['jenis' => $pengajuan->jenis, 'jenisNama' => ucfirst($pengajuan->jenis),
            'jenisPenghasilanOptions' => $this->jenisPenghasilanOptions($pengajuan->jenis),
            'bankOptions' => $this->bankOptions($pengajuan->jenis),
            'activeTw' => $pengajuan->triwulan, 'drkOptions' => $options, 'drkError' => $error, 'pengajuan' => $pengajuan,
            'adminStatusEdit' => $adminStatusEdit,
            'selectedUnit' => $pengajuan->kode_pp, 'selectedUnitName' => $pengajuan->nama_pp]
            + $this->detailNavigation($request, $pengajuan));
    }

    private function jenisPenghasilanOptions(string $jenis): array
    {
        if ($jenis !== 'honor') {
            return [];
        }

        return JenisPenghasilan::query()->orderBy('kode_jenis')->get(['kode_jenis', 'nama_jenis_pph', 'tarif_pph', 'deskripsi'])
            ->map(fn (JenisPenghasilan $jenisPenghasilan) => [
                'value' => $jenisPenghasilan->kode_jenis,
                'description' => $jenisPenghasilan->nama_jenis_pph,
                'rate' => $jenisPenghasilan->tarif_pph,
                'deskripsi' => $jenisPenghasilan->deskripsi,
            ])->all();
    }

    private function bankOptions(string $jenis): array
    {
        if (!in_array($jenis, ['beban', 'honor'], true)) {
            return [];
        }

        return Bank::query()->where('status', 'aktif')->orderByRaw('UPPER(inisial)')->orderBy('kode_bank')->get(['kode_bank', 'inisial', 'nama_bank', 'status'])
            ->map(fn (Bank $bank) => [
                'value' => strtoupper(trim((string) $bank->inisial)),
                'code' => $bank->kode_bank,
                'description' => $bank->nama_bank,
                'status' => $bank->status,
                'active' => $bank->status === 'aktif' && trim((string) $bank->inisial) !== '',
                'aliases' => array_values(array_filter([$bank->kode_bank, $bank->nama_bank])),
            ])->all();
    }

    private function detailNavigation(Request $request, PencairanPengajuan $pengajuan): array
    {
        $activeMenu = 'pengajuan';
        if (Session::get('user_role') === 'admin' && in_array($request->query('menu'), ['transaksi', 'verifikasi', 'sla', 'sla-report', 'history'], true)) {
            $activeMenu = $request->query('menu');
        }
        $activeJenis = $pengajuan->jenis;
        $backUrl = match ($activeMenu) {
            'transaksi' => route('pencairan.transaksi', $activeJenis),
            'verifikasi' => route('pencairan.verifikasi'),
            'sla' => route('pencairan.sla'),
            'sla-report' => route('pencairan.sla-report', ['tab' => 'detail'] + $request->only(PencairanSlaReportController::DETAIL_QUERY_KEYS)),
            'history' => route('pencairan.history'),
            default => route('pencairan.pengajuan', [
                'jenis' => $activeJenis,
                'tab' => in_array($pengajuan->status, PencairanPengajuan::STATUS_NONAKTIF, true) ? 'nonaktif' : 'aktif',
            ]),
        };

        return compact('activeMenu', 'activeJenis', 'backUrl');
    }

    private function requireAdmin(): void
    {
        if (Session::get('user_role') !== 'admin') {
            abort(403, 'Akses ditolak.');
        }
    }
}
