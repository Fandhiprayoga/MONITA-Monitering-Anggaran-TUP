@extends('layouts.app')

@section('title', 'Dashboard Pencairan | MONITA')

@section('content')
    @include('main.pencairan.period-nav-styles')
    @include('main.pencairan.budget-table-styles')
    @if ($actor['role'] === 'admin')
        <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/css/select2.min.css">
    @endif
    <style>
        .dashboard-unit-select2 .select2-selection--single {
            min-height: 44px;
            border: 1px solid #ced4da;
            border-radius: 8px;
            padding: 0.65rem 2rem 0.65rem 0.75rem;
        }

        .dashboard-unit-select2 .select2-selection--single .select2-selection__rendered {
            padding: 0;
            line-height: 21px;
            color: #212529;
        }

        .dashboard-unit-select2 .select2-selection--single .select2-selection__arrow {
            height: 42px;
            right: 8px;
        }

        .dashboard-unit-select2.select2-container--focus .select2-selection--single {
            border-color: #2689e2;
            box-shadow: 0 0 0 1px var(--bs-primary);
        }

        .dashboard-stat-card {
            text-decoration: none;
            transition: box-shadow 0.15s ease, transform 0.15s ease;
        }

        .dashboard-stat-card:hover,
        .dashboard-stat-card:focus-visible {
            box-shadow: 0 6px 16px rgba(15, 23, 42, 0.1);
            transform: translateY(-2px);
        }

        .dashboard-stat-card:focus-visible {
            outline: 3px solid rgba(29, 78, 216, 0.35);
            outline-offset: 2px;
        }
    </style>
    @php
        $rupiah = fn ($value) => \App\Services\PencairanDashboardService::rupiah($value);
        $parameters = ['tahun' => $year, 'unit' => $unit];
        $listingParameters = ['tahun' => $year, 'tw' => $period];
        if ($actor['role'] === 'admin' && $unit !== '') {
            $listingParameters['pp'] = $unit;
        }
    @endphp
    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <div>
            <h3 class="mb-1">Dashboard Pencairan Anggaran</h3>
            <p class="text-muted mb-0">Ringkasan anggaran dan pengajuan per unit.</p>
        </div>
    </div>

    <div class="card">
        <div class="card-body">
            <form method="GET" action="{{ route('pencairan.dashboard') }}" class="row g-3 align-items-end">
                <input type="hidden" name="tw" value="{{ $period }}">
                @if ($actor['role'] === 'admin')
                    <div class="col-md-5">
                        <label for="dashboard-unit" class="form-label">Unit</label>
                        <select id="dashboard-unit" name="unit" class="form-select">
                            @foreach ($units as $code => $name)
                                <option value="{{ $code }}" @selected($unit === (string) $code)>{{ $code }} - {{ $name }}</option>
                            @endforeach
                        </select>
                    </div>
                @else
                    <div class="col-md-5">
                        <span class="form-label d-block">Unit</span>
                        <strong>{{ $unit }} - {{ $units[$unit] }}</strong>
                    </div>
                @endif
                <div class="col-md-3">
                    <label for="dashboard-year" class="form-label">Tahun anggaran</label>
                    <select id="dashboard-year" name="tahun" class="form-select">
                        @foreach ($years as $availableYear)
                            <option value="{{ $availableYear }}" @selected($year === $availableYear)>{{ $availableYear }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-auto"><button type="submit" class="btn btn-primary">Tampilkan</button></div>
            </form>
        </div>
    </div>

    <nav class="dashboard-period-nav mb-4" aria-label="Periode dashboard pencairan">
        <div class="nav nav-pills flex-wrap gap-2">
            @foreach (['1' => 'TW1', '2' => 'TW2', '3' => 'TW3', '4' => 'TW4', 'tahunan' => 'Tahunan'] as $value => $label)
                <a class="nav-link {{ $period === (string) $value ? 'active' : '' }}"
                    @if ($period === (string) $value) aria-current="page" @endif
                    href="{{ route('pencairan.dashboard', $parameters + ['tw' => $value]) }}">{{ $label }}</a>
            @endforeach
        </div>
    </nav>

    @if ($error)
        <div class="alert alert-danger" role="alert">{{ $error }}</div>
    @else
        <p class="text-muted small">Pagu berasal dari saldo awal DRK BANG dan OPERASIONAL. Realisasi adalah bruto pengajuan selesai di MONITA, bukan konfirmasi pembayaran eksternal. Pengajuan yang ditandai dummy tidak termasuk perhitungan dashboard.</p>
        <div class="row">
            @foreach ([
                ['Pagu Anggaran', 'pagu', 'bg-secondary-dark'],
                ['Realisasi Anggaran', 'realisasi', 'bg-teal-900'],
                ['Dalam Proses Pencairan', 'proses', 'bg-yellow-900'],
                ['Saldo Tersedia', 'saldo', 'bg-primary-dark'],
            ] as [$label, $key, $class])
                <div class="col-sm-6 col-xl-3">
                    <div class="card {{ $class }} dashnum-card text-white">
                        <div class="card-body">
                            <div class="small opacity-75">{{ $label }}</div>
                            <div class="amount-text mt-2">{{ $rupiah($data['totals'][$key]) }}</div>
                            <div class="small mt-2">
                                @if ($data['percentages'] !== null)
                                    {{ $data['percentages'][$key] }}% dari Pagu Anggaran
                                @else
                                    Persentase tidak tersedia (pagu nol atau negatif)
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card">
            <div class="card-body">
                <h5>Komposisi Anggaran</h5>
                <p class="text-muted small">Selesai dan dalam proses menggunakan total bruto pengajuan MONITA.</p>
                @if ($data['chart'])
                    <div class="d-flex overflow-hidden rounded-pill border" style="height: 32px" role="img"
                        aria-label="Selesai {{ $rupiah($data['totals']['realisasi']) }}, dalam proses {{ $rupiah($data['totals']['proses']) }}, saldo tersedia {{ $rupiah($data['totals']['saldo']) }}">
                        <div class="bg-success" style="width: {{ $data['chart']['realisasi'] }}%"></div>
                        <div class="bg-warning" style="width: {{ $data['chart']['proses'] }}%"></div>
                        <div class="bg-white" style="width: {{ $data['chart']['saldo'] }}%"></div>
                    </div>
                @else
                    <div class="alert alert-warning mb-2">Grafik tidak dapat ditampilkan karena pagu nol/negatif atau salah satu komponen bernilai negatif. Periksa angka anggaran di bawah.</div>
                @endif
                <div class="d-flex flex-wrap gap-3 mt-3 small">
                    <span><span class="badge bg-success">&nbsp;</span> Selesai: {{ $rupiah($data['totals']['realisasi']) }}</span>
                    <span><span class="badge bg-warning">&nbsp;</span> Dalam proses: {{ $rupiah($data['totals']['proses']) }}</span>
                    <span><span class="badge bg-white border">&nbsp;</span> Saldo tersedia: {{ $rupiah($data['totals']['saldo']) }}</span>
                </div>
            </div>
        </div>

        <div class="row">
            @foreach ([
                ['Total Pengajuan', 'total', 'ti-list', ['tab' => 'semua', 'cakupan' => 'dashboard']],
                ['Selesai', 'completed', 'ti-circle-check', ['tab' => 'nonaktif', 'cakupan' => 'dashboard', 'status' => 'completed']],
                ['Dalam Proses', 'process', 'ti-clock', ['tab' => 'aktif', 'cakupan' => 'proses']],
                ['Perlu Perbaikan', 'returned', 'ti-alert-circle', ['tab' => 'aktif', 'cakupan' => 'dashboard', 'status' => 'returned']],
            ] as [$label, $key, $icon, $filters])
                <div class="col-6 col-xl-3">
                    <a href="{{ route('pencairan.pengajuan', $filters + $listingParameters) }}"
                        aria-label="Lihat daftar: {{ $label }}"
                        class="card dashboard-stat-card">
                        <div class="card-body">
                            <i class="ti {{ $icon }} fs-3 text-primary" aria-hidden="true"></i>
                            <div class="display-6 fw-bold mt-2">{{ $data['counts'][$key] }}</div>
                            <span class="text-muted">{{ $label }}</span>
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
        <p class="text-muted small">Total tidak termasuk draft dan dibatalkan. Status yang ditampilkan adalah status saat ini.</p>

        <div class="card">
            <div class="card-header">
                <h5 class="mb-1">Detail Anggaran Unit</h5>
                <p class="text-muted mb-0">DRK jenis BANG dan OPERASIONAL{{ $period === 'tahunan' ? ', digabung per DRK, akun dan jenis.' : '.' }}</p>
            </div>
            <div class="card-body">
                <div class="table-responsive dashboard-budget-scroll" role="region" aria-label="Detail Anggaran Unit" tabindex="0">
                    <table class="table table-striped table-bordered align-middle mb-0 dashboard-budget-table">
                        <thead class="bg-secondary text-center">
                            <tr>
                                <th class="text-white" scope="col">DRK</th>
                                <th class="text-white" scope="col">Akun</th>
                                <th class="text-white" scope="col">Jenis</th>
                                <th class="text-white" scope="col">Uraian DRK</th>
                                <th class="text-white" scope="col">Saldo Awal</th>
                                <th class="text-white" scope="col">Realisasi</th>
                                <th class="text-white" scope="col">Dalam Proses</th>
                                <th class="text-white" scope="col">Saldo Terkini</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($data['rows'] as $row)
                                <tr>
                                    <td>{{ $row['drk'] }}</td><td>{{ $row['akun'] }}</td><td>{{ $row['tipe'] }}</td><td>{{ $row['uraian'] }}</td>
                                    <td class="text-end text-nowrap">{{ $rupiah($row['pagu']) }}</td>
                                    <td class="text-end text-nowrap">{{ $rupiah($row['realisasi']) }}</td>
                                    <td class="text-end text-nowrap">{{ $rupiah($row['proses']) }}</td>
                                    <td class="text-end text-nowrap">{{ $rupiah($row['saldo']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="8" class="text-center text-muted py-4">Tidak ada DRK BANG atau OPERASIONAL untuk periode ini.</td></tr>
                            @endforelse
                        </tbody>
                        <tfoot class="table-light fw-bold">
                            <tr>
                                <th scope="row" colspan="4" class="text-center">Total</th>
                                @foreach (['pagu', 'realisasi', 'proses', 'saldo'] as $key)
                                    <td class="text-end text-nowrap">{{ $rupiah($data['totals'][$key]) }}</td>
                                @endforeach
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        </div>
    @endif
@endsection

@if ($actor['role'] === 'admin')
    @push('scripts')
        <script src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/select2.min.js"></script>
        <script src="https://cdnjs.cloudflare.com/ajax/libs/select2/4.0.13/js/i18n/id.min.js"></script>
        <script>
            if (typeof window.jQuery?.fn.select2 === 'function') {
                const unitSelector = window.jQuery('#dashboard-unit').select2({
                    width: '100%',
                    language: 'id',
                });
                unitSelector.next('.select2-container').addClass('dashboard-unit-select2');
            } else {
                console.error('Select2 untuk filter unit dashboard gagal dimuat.');
            }
        </script>
    @endpush
@endif
