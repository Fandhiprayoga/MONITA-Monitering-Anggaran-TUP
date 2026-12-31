<?php

namespace Tests\Feature;

use App\Models\PencairanActor;
use App\Models\PencairanPengajuan;
use App\Models\PencairanSlaPolicy;
use App\Services\GoogleSheetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PencairanAdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private PencairanActor $admin;
    private string $drk = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setDate(2026, 11, 25));
        config(['pencairan.archive_spreadsheet_ids' => [2026 => 'configured-spreadsheet']]);
        $this->admin = PencairanActor::create([
            'source_key' => 'admin', 'username' => 'admin', 'name' => 'Admin', 'role' => 'admin',
        ]);
        $this->mock(GoogleSheetService::class, function ($mock) {
            $mock->shouldReceive('getUnitsFromSheet')->andReturn([]);
            $mock->shouldReceive('getPencairanUnitsFromSheet')->andReturn(['PP01' => 'Unit Satu', 'PP02' => 'Unit Dua']);
            $mock->shouldReceive('getPencairanDrkOptions')->andReturn([[
                'id' => $this->drk, 'drk_tup' => 'DRK-1', 'kode_akun' => '001',
                'tipe' => 'BANG', 'uraian_drk' => 'Kegiatan', 'saldo_awal' => '1000,00',
            ]]);
            $mock->shouldReceive('getPencairanDrkOptionsForUnits')->andReturnUsing(function ($units, $quarter, $year) {
                $options = [];
                foreach ($units as $unit) {
                    $options[$unit] = [[
                        'id' => $this->drk, 'drk_tup' => 'DRK-1', 'kode_akun' => '001',
                        'tipe' => 'BANG', 'uraian_drk' => 'Kegiatan', 'saldo_awal' => '1000,00',
                    ]];
                }
                return $options;
            });
        });
        $this->login();
    }

    private function login(string $role = 'admin'): void
    {
        $this->withSession([
            'user_authenticated' => true, 'user_role' => $role,
            'user_data' => ['username' => 'admin', 'role' => $role, 'kode_pp' => 'PP01', 'nama_pp' => 'Unit Satu'],
        ]);
    }

    private function pengajuan(string $status, string $jenis = 'beban', string $unit = 'PP01', int $tw = 4, array $extra = []): PencairanPengajuan
    {
        return PencairanPengajuan::create($extra + [
            'jenis' => $jenis, 'status' => $status, 'kode_pp' => $unit, 'nama_pp' => $unit,
            'created_by_actor_id' => $this->admin->id, 'tahun_anggaran' => 2026, 'triwulan' => $tw,
            'drk_source_id' => $this->drk, 'total_bruto' => '100.00',
            'first_submitted_at' => $status === 'draft' ? null : '2026-11-12 08:00:00',
        ]);
    }

    private function event(PencairanPengajuan $pengajuan, string $action, string $date, int $revision = 1): void
    {
        $pengajuan->histories()->create([
            'action' => $action, 'revision_no' => $revision, 'to_status' => 'submitted',
            'actor_id' => $this->admin->id, 'actor_name' => 'Admin', 'actor_role' => 'admin',
            'created_at' => $date,
        ]);
    }

    public function test_stat_cards_open_matching_submission_lists_with_dashboard_filters(): void
    {
        $this->pengajuan('submitted', 'beban', 'PP01', 4);
        $this->pengajuan('returned', 'honor', 'PP01', 1);
        $this->pengajuan('verified', 'imprestfund', 'PP01', 2);
        $this->pengajuan('verified', 'beban', 'PP01', 3);
        $this->pengajuan('verified', 'honor', 'PP01', 4);
        $this->pengajuan('cancelled', 'beban', 'PP01', 2);
        $this->pengajuan('draft', 'honor', 'PP01', 1);
        $this->pengajuan('verified', 'honor', 'PP02', 2);
        $this->pengajuan('submitted', 'honor', 'PP01', 3, ['header_snapshot' => ['dummy' => true]]);

        $response = $this->get(route('pencairan.dashboard-admin', [
            'tahun' => 2026, 'tw' => 'tahunan', 'unit' => 'PP01',
        ]))->assertOk();
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($response->getContent());
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($document);
        $scope = ['tahun' => 2026, 'tw' => 'tahunan', 'pp' => 'PP01'];
        $cards = [
            'Pengajuan Masuk' => [['tab' => 'semua', 'cakupan' => 'masuk'], 6],
            'Dikembalikan untuk Revisi' => [['tab' => 'aktif', 'cakupan' => 'masuk', 'status' => 'returned'], 1],
            'Menunggu Verifikasi' => [['tab' => 'aktif', 'cakupan' => 'masuk', 'status' => 'submitted'], 1],
            'Antrean Imprestfund' => [['tab' => 'aktif', 'cakupan' => 'masuk', 'status' => 'verified', 'jenis' => 'imprestfund'], 1],
            'Antrean Beban' => [['tab' => 'aktif', 'cakupan' => 'masuk', 'status' => 'verified', 'jenis' => 'beban'], 1],
            'Antrean Honor' => [['tab' => 'aktif', 'cakupan' => 'masuk', 'status' => 'verified', 'jenis' => 'honor'], 1],
            'Total Layanan' => [['tab' => 'semua', 'cakupan' => 'masuk'], 6],
            'Imprestfund' => [['tab' => 'semua', 'cakupan' => 'masuk', 'jenis' => 'imprestfund'], 1],
            'Beban' => [['tab' => 'semua', 'cakupan' => 'masuk', 'jenis' => 'beban'], 3],
            'Honor' => [['tab' => 'semua', 'cakupan' => 'masuk', 'jenis' => 'honor'], 2],
        ];

        foreach ($cards as $label => [$filters, $expectedCount]) {
            $link = $xpath->query('//a[@aria-label="Lihat daftar: '.$label.'"]')->item(0);
            $this->assertNotNull($link, 'Missing link for '.$label);
            $url = $link->getAttribute('href');
            $this->assertSame(route('pencairan.pengajuan', $filters + $scope), $url);
            $items = $this->get($url)->assertOk()->viewData('items');
            $this->assertSame($expectedCount, $items->total(), 'Unexpected result count for '.$label);
        }
    }

    public function test_admin_counts_and_all_units_budget_are_consistent(): void
    {
        $this->pengajuan('submitted');
        $this->pengajuan('returned', 'honor');
        $this->pengajuan('verified', 'imprestfund');
        $this->pengajuan('cancelled', 'beban', 'PP02');
        $this->pengajuan('draft');
        $this->pengajuan('completed', 'beban', 'PP01', 3);
        $this->pengajuan('completed', 'honor', 'PP01', 4, ['header_snapshot' => ['dummy' => true]]);

        $response = $this->get(route('pencairan.dashboard-admin', ['tahun' => 2026, 'tw' => 4]))->assertOk()
            ->assertSee('Dashboard Pencairan Admin')->assertSee('Unit Dua')->assertSee('Belum ada data')
            ->assertSee('table-responsive dashboard-budget-scroll', false)
            ->assertSee('dashboard-budget-table', false)
            ->assertSee('Salin Semua ke Excel')
            ->assertSee('data-budget-row', false)
            ->assertSee('position: sticky', false)
            ->assertSee(route('pencairan.dashboard-admin'));
        foreach (['ti-inbox', 'ti-arrow-back', 'ti-clipboard-check', 'ti-wallet', 'ti-receipt', 'ti-users'] as $icon) {
            $response->assertSee($icon);
        }
        foreach (['masuk', 'returned', 'submitted', 'imprestfund_queue', 'beban_queue', 'honor_queue'] as $key) {
            $response->assertSee('card submission-stat-card submission-stat-card--'.$key, false);
        }
        $this->assertSame(4, substr_count($response->getContent(), 'service-stat-card'));
        $this->assertSame(4, substr_count($response->getContent(), 'class="sla-gauge mx-auto my-3"'));
        $this->assertSame(0, substr_count($response->getContent(), '<line x1="100" y1="90"'));
        $response->assertSeeInOrder([
            'Total Layanan</div>',
            '>4</div>',
            'Dibatalkan: <strong>1</strong>',
            'ti ti-list',
            'Imprestfund</div>',
            '>1</div>',
            '>Pencairan</div>',
            'ti ti-wallet',
            'Beban</div>',
            '>1</div>',
            '>Transaksi</div>',
            'ti ti-receipt',
            'Honor</div>',
            '>1</div>',
            '>Transaksi</div>',
            'ti ti-users',
        ], false);
        $this->assertSame([
            'masuk' => 4, 'returned' => 1, 'submitted' => 1,
            'imprestfund_queue' => 1, 'beban_queue' => 0, 'honor_queue' => 0,
            'total' => 4, 'cancelled' => 1, 'imprestfund' => 1, 'beban' => 1, 'honor' => 1,
        ], $response->viewData('statistics')['counts']);
        $budget = $response->viewData('budget');
        $this->assertCount(2, $budget['rows']);
        $this->assertSame('2000.00', (string) $budget['totals']['pagu']->toScale(2));
        $this->assertSame('200.00', (string) $budget['totals']['proses']->toScale(2));
        $this->assertSame('1800.00', (string) $budget['totals']['saldo']->toScale(2));

        $filtered = $this->get(route('pencairan.dashboard-admin', ['unit' => 'PP02', 'tw' => 4]))->assertOk();
        $this->assertSame(1, $filtered->viewData('statistics')['counts']['total']);
        $this->assertCount(1, $filtered->viewData('budget')['rows']);
    }

    public function test_budget_footer_reflects_unit_and_period_filters(): void
    {
        $this->pengajuan('completed', 'beban', 'PP01', 4);
        $this->pengajuan('submitted', 'beban', 'PP02', 4);

        $all = $this->get(route('pencairan.dashboard-admin', ['tahun' => 2026, 'tw' => 4]))->assertOk();
        $this->assertMatchesRegularExpression('/<tfoot\b[^>]*>\s*<tr>\s*<th scope="row" colspan="5" class="text-center">Total<\/th>\s*<td[^>]*>Rp 2\.000,00<\/td>\s*<td[^>]*>Rp 100,00<\/td>\s*<td[^>]*>Rp 100,00<\/td>\s*<td[^>]*>Rp 1\.800,00<\/td>\s*<\/tr>\s*<\/tfoot>/', $all->getContent());

        $filtered = $this->get(route('pencairan.dashboard-admin', ['tahun' => 2026, 'tw' => 4, 'unit' => 'PP02']))->assertOk();
        $this->assertMatchesRegularExpression('/<tfoot\b[^>]*>.*?Rp 1\.000,00.*?Rp 0,00.*?Rp 100,00.*?Rp 900,00.*?<\/tfoot>/s', $filtered->getContent());

        $annual = $this->get(route('pencairan.dashboard-admin', ['tahun' => 2026, 'tw' => 'tahunan', 'unit' => 'PP02']))->assertOk();
        $this->assertMatchesRegularExpression('/<tfoot\b[^>]*>.*?Rp 4\.000,00.*?Rp 0,00.*?Rp 100,00.*?Rp 3\.900,00.*?<\/tfoot>/s', $annual->getContent());
    }

    public function test_sla_uses_latest_completed_stage_and_excludes_missing_samples(): void
    {
        $p = $this->pengajuan('completed', 'imprestfund');
        $this->event($p, 'submit', '2026-11-12 08:00:00');
        $this->event($p, 'verify', '2026-11-16 08:00:00');
        $this->event($p, 'complete', '2026-11-19 08:00:00');
        $this->pengajuan('completed', 'imprestfund');
        $this->pengajuan('submitted', 'honor');
        $stages = $this->get(route('pencairan.dashboard-admin', ['tw' => 4]))->assertOk()->viewData('statistics')['stages'];
        $this->assertSame(1, $stages['verifikasi']['tepat_waktu']);
        $this->assertSame(1, $stages['verifikasi']['data_missing']);
        $this->assertSame(100.0, $stages['verifikasi']['percent']);
        $this->assertSame(2.0, $stages['verifikasi']['average']);
        $this->assertSame(1, $stages['transaksi_imprestfund']['terlambat']);
        $this->assertSame(1, $stages['transaksi_imprestfund']['data_missing']);
        $this->assertSame(0.0, $stages['transaksi_imprestfund']['percent']);
        $this->assertSame(3.0, $stages['transaksi_imprestfund']['average']);
        $this->assertNull($stages['transaksi_honor']['percent']);
        $this->assertSame(2, $stages['verifikasi']['target']);
        $this->assertSame(0.8, $stages['verifikasi']['needle_fraction']);
        $this->assertNull($stages['transaksi_honor']['needle_fraction']);
    }

    public function test_sla_gauge_averages_report_durations_without_changing_sla_results(): void
    {
        $sameDay = $this->pengajuan('completed', 'imprestfund');
        $this->event($sameDay, 'submit', '2026-11-16 08:00:00');
        $this->event($sameDay, 'verify', '2026-11-16 10:00:00');
        $this->event($sameDay, 'complete', '2026-11-16 14:00:00');

        $later = $this->pengajuan('verified', 'beban');
        $this->event($later, 'submit', '2026-11-16 08:00:00');
        $this->event($later, 'verify', '2026-11-19 08:00:00');
        $this->pengajuan('completed', 'imprestfund');

        $response = $this->get(route('pencairan.dashboard-admin', ['tw' => 4]))
            ->assertOk()
            ->assertSee('Rata-rata: 2,0 hari kerja')
            ->assertSee('Rata-rata: 1,0 hari kerja')
            ->assertSee('Durasi 0 hari kerja yang tepat waktu dihitung sebagai 1 hari kerja');
        $stages = $response->viewData('statistics')['stages'];

        $this->assertSame(2.0, $stages['verifikasi']['average']);
        $this->assertSame(0.8, $stages['verifikasi']['needle_fraction']);
        $this->assertSame(1, $stages['verifikasi']['tepat_waktu']);
        $this->assertSame(1, $stages['verifikasi']['terlambat']);
        $this->assertSame(1, $stages['verifikasi']['data_missing']);
        $this->assertSame(1.0, $stages['transaksi_imprestfund']['average']);
        $this->assertSame(0.4, $stages['transaksi_imprestfund']['needle_fraction']);
        $this->assertSame(1, $stages['transaksi_imprestfund']['tepat_waktu']);
    }

    public function test_sla_gauge_uses_current_target_and_warns_when_historical_target_differs(): void
    {
        PencairanSlaPolicy::create([
            'effective_from' => '2026-11-20', 'verifikasi' => 4, 'transaksi_imprestfund' => 2,
            'transaksi_beban' => 5, 'transaksi_honor' => 5, 'created_by' => $this->admin->id,
        ]);
        $p = $this->pengajuan('verified');
        $this->event($p, 'submit', '2026-11-12 08:00:00');
        $this->event($p, 'verify', '2026-11-17 08:00:00');
        $response = $this->get(route('pencairan.dashboard-admin'))->assertOk()
            ->assertSee('Maks 4 hari kerja')->assertSee('Rata-rata: 3,0 hari kerja')
            ->assertSee('<text x="180" y="108" text-anchor="middle" font-size="10" fill="#64748b">Over</text>', false)
            ->assertSee('Target historis sampel: 2 hari kerja; berbeda dari target saat ini.')
            ->assertSee('M 20 90 A 80 80 0 0 1 164.721 42.977', false)
            ->assertSee('M 164.721 42.977 A 80 80 0 0 1 180 90', false)
            ->assertSee('x2="121.631" y2="23.426"', false)
            ->assertSee('skala 0 sampai 5 hari kerja', false);
        $stage = $response->viewData('statistics')['stages']['verifikasi'];
        $this->assertSame(4, $stage['target']);
        $this->assertSame([2], $stage['historical_targets']);
        $this->assertTrue($stage['different_targets']);
        $this->assertSame(1, $stage['terlambat']);
        $this->assertSame(0.6, $stage['needle_fraction']);
    }

    public function test_sla_gauge_clamps_needle_but_keeps_actual_value_when_average_exceeds_scale(): void
    {
        $p = $this->pengajuan('verified');
        $this->event($p, 'submit', '2026-11-02 08:00:00');
        $this->event($p, 'verify', '2026-11-16 08:00:00');
        $response = $this->get(route('pencairan.dashboard-admin'))->assertOk()
            ->assertSee('Rata-rata: 10,0 hari kerja')->assertSee('Rata-rata melebihi batas skala.')
            ->assertSee('x2="170.000" y2="90.000"', false);
        $stage = $response->viewData('statistics')['stages']['verifikasi'];
        $this->assertSame(1, $stage['needle_fraction']);
        $this->assertFalse($stage['different_targets']);
    }

    public function test_annual_budget_sums_quarters_and_filters_are_validated(): void
    {
        $this->pengajuan('completed', 'beban', 'PP01', 1);
        $response = $this->get(route('pencairan.dashboard-admin', ['unit' => 'PP01', 'tahun' => 2026, 'tw' => 'tahunan']))->assertOk();
        $this->assertSame('4000.00', (string) $response->viewData('budget')['totals']['pagu']->toScale(2));
        $this->assertSame('3900.00', (string) $response->viewData('budget')['totals']['saldo']->toScale(2));
        $this->get(route('pencairan.dashboard-admin', ['unit' => 'UNKNOWN']))->assertStatus(422);
        $this->get(route('pencairan.dashboard-admin', ['tw' => '5']))->assertSessionHasErrors('tw');
    }

    public function test_year_filter_uses_only_years_configured_in_settings(): void
    {
        config(['pencairan.archive_spreadsheet_ids' => [
            2024 => 'spreadsheet-2024',
            2026 => 'spreadsheet-2026',
            2027 => 'spreadsheet-2027',
        ]]);

        $response = $this->get(route('pencairan.dashboard-admin'))->assertOk();

        $this->assertSame([2027, 2026, 2024], $response->viewData('years'));
        $this->assertSame(2026, $response->viewData('year'));
        $response->assertSee('<option value="2026" selected>2026</option>', false)
            ->assertSee('<option value="2024"', false)
            ->assertDontSee('<option value="2025">2025</option>', false);
        $this->get(route('pencairan.dashboard-admin', ['tahun' => 2027]))->assertOk()
            ->assertViewHas('year', 2027)
            ->assertSee('<option value="2027" selected>2027</option>', false);
        $this->get(route('pencairan.dashboard-admin', ['tahun' => 2025]))
            ->assertSessionHasErrors('tahun');
    }

    public function test_year_filter_falls_back_to_latest_configured_year_when_current_year_is_unavailable(): void
    {
        config(['pencairan.archive_spreadsheet_ids' => [
            2024 => 'spreadsheet-2024',
            2025 => 'spreadsheet-2025',
        ]]);

        $this->get(route('pencairan.dashboard-admin'))->assertOk()
            ->assertViewHas('year', 2025)
            ->assertSee('<option value="2025" selected>2025</option>', false);
    }

    public function test_resubmitted_pengajuan_is_counted_once_and_uses_latest_finished_verification(): void
    {
        $p = $this->pengajuan('returned', 'beban');
        $this->event($p, 'submit', '2026-11-02 08:00:00');
        $this->event($p, 'verify', '2026-11-06 08:00:00');
        $this->event($p, 'return', '2026-11-06 09:00:00');
        $this->event($p, 'submit', '2026-11-09 08:00:00', 2);
        $this->event($p, 'verify', '2026-11-10 08:00:00', 2);
        $this->event($p, 'return', '2026-11-10 09:00:00', 2);
        $stats = $this->get(route('pencairan.dashboard-admin'))->assertOk()->viewData('statistics');
        $this->assertSame(1, $stats['counts']['masuk']);
        $this->assertSame(1, $stats['counts']['returned']);
        $this->assertSame(1, $stats['stages']['verifikasi']['tepat_waktu']);
        $this->assertSame(0, $stats['stages']['verifikasi']['terlambat']);
        $this->assertSame(1.0, $stats['stages']['verifikasi']['average']);
    }

    public function test_sheet_failure_and_unknown_units_never_expose_partial_budget(): void
    {
        $this->pengajuan('submitted', 'beban', 'UNKNOWN');
        $response = $this->get(route('pencairan.dashboard-admin'))->assertStatus(503)
            ->assertSee('tidak tersedia dalam daftar spreadsheet');
        $this->assertNull($response->viewData('budget'));
        PencairanPengajuan::query()->delete();
        $this->mock(GoogleSheetService::class, function ($mock) {
            $mock->shouldReceive('getUnitsFromSheet')->andReturn([]);
            $mock->shouldReceive('getPencairanUnitsFromSheet')->andReturn(['PP01' => 'Unit Satu', 'PP02' => 'Unit Dua']);
            $mock->shouldReceive('getPencairanDrkOptionsForUnits')->andThrow(new \RuntimeException('private upstream error'));
        });
        $response = $this->get(route('pencairan.dashboard-admin'))->assertStatus(503)
            ->assertDontSee('private upstream error')->assertSee('Total dan rincian anggaran tidak ditampilkan');
        $this->assertNull($response->viewData('budget'));
    }

    public function test_non_admin_cannot_access_dashboard_or_see_sidebar_entry(): void
    {
        $this->login('user');
        $this->get(route('pencairan.dashboard-admin'))->assertForbidden();
        $this->get(route('pencairan.dashboard'))->assertOk()->assertDontSee('Dashboard Pencairan Admin');
    }
}
