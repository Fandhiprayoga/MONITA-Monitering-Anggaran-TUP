<?php

namespace Tests\Feature;

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LaporanController;
use App\Http\Controllers\SummaryController;
use App\Services\GoogleSheetService;
use Google\Service\Sheets;
use Google\Service\Sheets\BatchGetValuesResponse;
use Google\Service\Sheets\Resource\Spreadsheets;
use Google\Service\Sheets\Resource\SpreadsheetsValues;
use Google\Service\Sheets\Spreadsheet;
use Google\Service\Sheets\ValueRange;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use Tests\TestCase;

class SpreadsheetErrorHandlingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(GoogleSheetService::class, function ($mock) {
            $mock->shouldReceive('getUnitsFromSheet')->andReturn(['PP01' => 'Unit Satu']);
        });
    }

    private function loginAs(string $role): void
    {
        $this->withSession([
            'user_authenticated' => true,
            'user_role' => $role,
            'user_data' => ['username' => 'test', 'role' => $role, 'kode_pp' => 'PP01', 'nama_pp' => 'Unit Satu'],
        ]);
    }

    private function mockSheets(string $controller, Sheets $sheets): void
    {
        $this->partialMock($controller, function ($mock) use ($sheets) {
            $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive('getGoogleSheetService')->once()->andReturn($sheets);
        });
    }

    public static function pages(): array
    {
        return [
            'dashboard' => [DashboardController::class, '/dashboard?tw=1', 'Dashboard'],
            'summary' => [SummaryController::class, '/summary/triwulan/2', 'Summary Anggaran Triwulan 2'],
            'laporan' => [LaporanController::class, '/laporan/triwulan/3', 'Laporan Triwulan 3'],
        ];
    }

    #[DataProvider('pages')]
    public function test_api_errors_show_on_the_current_page_for_non_admins(string $controller, string $url, string $title): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $resource = Mockery::mock($controller === SummaryController::class ? Spreadsheets::class : SpreadsheetsValues::class);
        $resource->shouldReceive('get')->once()->andThrow(new \RuntimeException('private API details'));
        if ($controller === SummaryController::class) {
            $sheets->spreadsheets = $resource;
        } else {
            $sheets->spreadsheets_values = $resource;
        }
        $this->mockSheets($controller, $sheets);

        $this->get($url)->assertStatus(503)->assertSee($title)
            ->assertSee('administrator')
            ->assertDontSee('private API details');
    }

    #[DataProvider('pages')]
    public function test_api_errors_keep_admin_redirect_to_settings(string $controller, string $url, string $title): void
    {
        $this->loginAs('admin');
        $sheets = new Sheets();
        $resource = Mockery::mock($controller === SummaryController::class ? Spreadsheets::class : SpreadsheetsValues::class);
        $resource->shouldReceive('get')->once()->andThrow(new \RuntimeException('API failure'));
        if ($controller === SummaryController::class) {
            $sheets->spreadsheets = $resource;
        } else {
            $sheets->spreadsheets_values = $resource;
        }
        $this->mockSheets($controller, $sheets);

        $this->get($url)->assertRedirect(route('settings.index'))->assertSessionHas('error');
    }

    public function test_empty_dashboard_data_stays_on_dashboard_for_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $values = Mockery::mock(SpreadsheetsValues::class);
        $values->shouldReceive('get')->andReturn(new ValueRange(['values' => []]));
        $values->shouldReceive('batchGet')->once()->andReturn(new BatchGetValuesResponse([
            'valueRanges' => array_fill(0, 4, ['values' => []]),
        ]));
        $sheets->spreadsheets_values = $values;
        $this->mockSheets(DashboardController::class, $sheets);

        $this->get('/dashboard?tw=1')->assertStatus(503)->assertSee('Dashboard')
            ->assertSee('Data Kode PP di Google Sheet saat ini kosong');
    }

    public function test_missing_summary_tab_stays_on_summary_for_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $resource = Mockery::mock(Spreadsheets::class);
        $resource->shouldReceive('get')->once()->andReturn(new Spreadsheet(['sheets' => []]));
        $sheets->spreadsheets = $resource;
        $this->mockSheets(SummaryController::class, $sheets);

        $this->get('/summary/triwulan/2')->assertStatus(503)
            ->assertSee('Summary Anggaran Triwulan 2')->assertSee('SUMMARY TW II');
    }

    public function test_empty_summary_stays_on_summary_for_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $resource = Mockery::mock(Spreadsheets::class);
        $resource->shouldReceive('get')->once()->andReturn(new Spreadsheet([
            'sheets' => [['properties' => ['title' => 'SUMMARY TW II']]],
        ]));
        $values = Mockery::mock(SpreadsheetsValues::class);
        $values->shouldReceive('get')->once()->andReturn(new ValueRange(['values' => []]));
        $sheets->spreadsheets = $resource;
        $sheets->spreadsheets_values = $values;
        $this->mockSheets(SummaryController::class, $sheets);

        $this->get('/summary/triwulan/2')->assertStatus(503)
            ->assertSee('Data summary untuk')->assertSee('belum tersedia atau masih kosong');
    }

    public function test_empty_laporan_stays_on_laporan_for_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $values = Mockery::mock(SpreadsheetsValues::class);
        $values->shouldReceive('get')->once()->andReturn(new ValueRange(['values' => []]));
        $sheets->spreadsheets_values = $values;
        $this->mockSheets(LaporanController::class, $sheets);

        $this->get('/laporan/triwulan/3')->assertStatus(503)
            ->assertSee('Laporan Triwulan 3')->assertSee('RAW Data TW III')->assertSee('kosong');
    }

    public function test_laporan_unit_list_api_failure_is_visible_to_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $values = Mockery::mock(SpreadsheetsValues::class);
        $values->shouldReceive('get')->once()->ordered()->andReturn(new ValueRange(['values' => [['unit']]]));
        $values->shouldReceive('get')->once()->ordered()->andThrow(new \RuntimeException('private API details'));
        $sheets->spreadsheets_values = $values;
        $this->mockSheets(LaporanController::class, $sheets);

        $this->get('/laporan/triwulan/3')->assertStatus(503)
            ->assertSee('Gagal memuat daftar unit')->assertDontSee('private API details');
    }

    public function test_laporan_client_initialization_failure_is_visible_to_non_admin(): void
    {
        $this->loginAs('user');
        $this->partialMock(LaporanController::class, function ($mock) {
            $mock->shouldAllowMockingProtectedMethods()
                ->shouldReceive('getGoogleSheetService')->once()->andThrow(new \RuntimeException('private credentials'));
        });

        $this->get('/laporan/triwulan/3')->assertStatus(503)
            ->assertSee('Gagal memuat data laporan')->assertDontSee('private credentials');
    }

    public function test_missing_laporan_tab_is_visible_to_non_admin(): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $values = Mockery::mock(SpreadsheetsValues::class);
        $values->shouldReceive('get')->once()->andThrow(new \RuntimeException('Unable to parse range'));
        $sheets->spreadsheets_values = $values;
        $this->mockSheets(LaporanController::class, $sheets);

        $this->get('/laporan/triwulan/3')->assertStatus(503)
            ->assertSee('RAW Data TW III')->assertSee('tidak ditemukan');
    }

    public function test_missing_summary_tab_still_redirects_admin_with_warning(): void
    {
        $this->loginAs('admin');
        $sheets = new Sheets();
        $resource = Mockery::mock(Spreadsheets::class);
        $resource->shouldReceive('get')->once()->andReturn(new Spreadsheet(['sheets' => []]));
        $sheets->spreadsheets = $resource;
        $this->mockSheets(SummaryController::class, $sheets);

        $this->get('/summary/triwulan/2')->assertRedirect(route('settings.index'))
            ->assertSessionHas('warning');
    }

    #[DataProvider('pages')]
    #[RunInSeparateProcess]
    public function test_successful_data_still_renders_the_original_page(string $controller, string $url, string $title): void
    {
        $this->loginAs('user');
        $sheets = new Sheets();
        $values = Mockery::mock(SpreadsheetsValues::class);
        $sheets->spreadsheets_values = $values;
        if ($controller === DashboardController::class) {
            $values->shouldReceive('get')->andReturn(new ValueRange(['values' => [['123']]]));
            $values->shouldReceive('batchGet')->once()->andReturn(new BatchGetValuesResponse([
                'valueRanges' => array_fill(0, 4, ['values' => [['123']]]),
            ]));
            $view = 'main.dashboard';
        } elseif ($controller === SummaryController::class) {
            $resource = Mockery::mock(Spreadsheets::class);
            $resource->shouldReceive('get')->once()->andReturn(new Spreadsheet([
                'sheets' => [['properties' => ['title' => 'SUMMARY TW II']]],
            ]));
            $sheets->spreadsheets = $resource;
            $values->shouldReceive('get')->once()->andReturn(new ValueRange(['values' => [['PP01']]]));
            $view = 'main.summary.tw2';
        } else {
            $values->shouldReceive('get')->twice()->andReturn(new ValueRange(['values' => [['PP01']]]));
            $view = 'main.laporan.tw3';
        }
        $this->mockSheets($controller, $sheets);

        $this->get($url)->assertOk()->assertViewIs($view);
    }
}
