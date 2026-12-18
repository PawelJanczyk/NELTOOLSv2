<?php

namespace Tests\Feature;

use App\Mail\DropxlReportMail;
use App\Mail\TestMail;
use App\Models\DropxlReport;
use App\Models\MailSetting;
use App\Models\TrendReport;
use App\Services\Mail\PanelMailer;
use App\Services\Trends\TrendReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class MailSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_page_shows_mail_form_and_saves_encrypted_password(): void
    {
        $this->withSession(['admin_authenticated' => true]);

        $this->get('/ustawienia')->assertOk()->assertSee('Poczta — wysyłka raportów e-mailem')->assertSee('Wysyłka e-maili jest wyłączona');

        $this->post('/ustawienia/poczta', [
            'host' => 'mail.example.test', 'security' => 'ssl', 'port' => 465, 'username' => 'sklep@example.test',
            'password' => 'tajne-haslo', 'notify_email' => 'raporty@example.test', 'dropxl_import_mail' => '1', 'from_name' => 'NELHOME',
        ])->assertRedirect('/ustawienia');

        $raw = DB::table('mail_settings')->value('password');
        $this->assertNotSame('tajne-haslo', $raw);
        $this->assertSame('tajne-haslo', MailSetting::current()->password);

        // puste hasło przy kolejnym zapisie nie kasuje zapisanego
        $this->post('/ustawienia/poczta', ['host' => 'mail.example.test', 'security' => 'tls', 'username' => 'sklep@example.test',
            'password' => '', 'notify_email' => 'raporty@example.test'])->assertSessionHasNoErrors()->assertRedirect('/ustawienia');
        $m = MailSetting::current();
        $this->assertSame('tajne-haslo', $m->password);
        $this->assertSame(587, $m->port);
        $this->assertFalse($m->dropxl_import_mail);

        $this->assertTrue(PanelMailer::apply());
        $this->assertSame('smtp', config('mail.default'));
        $this->assertSame('mail.example.test', config('mail.mailers.smtp.host'));
        $this->assertSame('sklep@example.test', config('mail.from.address'));
        $this->get('/ustawienia')->assertOk()->assertDontSee('tajne-haslo')->assertSee('wysyłka działa');
    }

    public function test_test_button_sends_mail_or_explains_what_is_missing(): void
    {
        Mail::fake();
        $this->withSession(['admin_authenticated' => true]);

        $this->post('/ustawienia/poczta/test')->assertRedirect('/ustawienia')->assertSessionHasErrors('mail');
        Mail::assertNothingSent();

        MailSetting::current()->update(['host' => 'h', 'username' => 'u@example.test', 'password' => 'p', 'notify_email' => 'r@example.test']);
        $this->post('/ustawienia/poczta/test')->assertSessionHas('status');
        Mail::assertSent(TestMail::class, fn ($m) => $m->hasTo('r@example.test'));
    }

    public function test_trend_report_is_not_marked_as_emailed_without_real_mail_transport(): void
    {
        Mail::fake();
        $this->assertFalse(PanelMailer::configured()); // testy: MAIL_MAILER=array
        $report = TrendReport::create(['status' => 'completed', 'trigger' => 'manual']);

        $this->assertFalse(app(TrendReportService::class)->mail($report, 'x@example.test'));
        $this->assertNull($report->refresh()->emailed_at);
        Mail::assertNothingSent();
    }

    public function test_dropxl_import_report_is_mailed_when_enabled(): void
    {
        Mail::fake();
        MailSetting::current()->update(['host' => 'h', 'username' => 'u@example.test', 'password' => 'p',
            'notify_email' => 'r@example.test', 'dropxl_import_mail' => true]);
        PanelMailer::apply();

        $svc = app(\App\Services\DropXl\DropXlImportService::class);
        $save = new \ReflectionMethod($svc, 'saveReport');
        $save->setAccessible(true);
        $id = $save->invoke($svc, ['kind' => 'import', 'state' => 'completed', 'created' => 3, 'skipped' => 1, 'failed' => 0, 'done' => 4]);

        $this->assertNotNull($id);
        Mail::assertSent(DropxlReportMail::class, function ($m) {
            $html = $m->render();

            return $m->hasTo('r@example.test') && str_contains($m->envelope()->subject, 'dodano 3') && str_contains($html, 'Otwórz pełny raport');
        });

        // wyłączone w ustawieniach = bez maila; raport aktywacji/stanów nigdy nie idzie mailem
        MailSetting::current()->update(['dropxl_import_mail' => false]);
        $save->invoke($svc, ['kind' => 'import', 'state' => 'completed', 'created' => 1]);
        Mail::assertSent(DropxlReportMail::class, 1);
        $this->assertSame(2, DropxlReport::count());
    }
}
