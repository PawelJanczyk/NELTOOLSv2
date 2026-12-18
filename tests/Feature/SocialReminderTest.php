<?php

namespace Tests\Feature;

use App\Mail\SocialReminderMail;
use App\Models\MailSetting;
use App\Models\SocialPost;
use App\Models\SocialSetting;
use App\Services\Social\SocialReminder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SocialReminderTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makePost(string $warsawTime, string $status = 'pending'): SocialPost
    {
        $at = Carbon::parse('2026-12-18 '.$warsawTime, 'Europe/Warsaw')->utc();

        return SocialPost::create([
            'post_date' => '2026-12-18', 'scheduled_for' => $at, 'status' => $status,
            'shopify_product_id' => 'gid://shopify/Product/'.random_int(1, 99999), 'handle' => 'p', 'title' => 'Fotel '.$warsawTime,
            'price' => 499, 'image_token' => \Illuminate\Support\Str::random(40), 'caption' => 'x',
        ]);
    }

    private function configureMail(): void
    {
        config(['mail.default' => 'array']);
        MailSetting::current()->update(['notify_email' => 'sklep@example.test']);
        config(['mail.default' => 'smtp']); // „prawdziwa” wysyłka — Mail::fake przechwytuje
        SocialSetting::current()->update(['enabled' => true, 'require_approval' => true]);
    }

    public function test_morning_and_soon_reminders(): void
    {
        Mail::fake();
        $this->configureMail();
        Carbon::setTestNow(Carbon::parse('2026-12-18 07:00', 'Europe/Warsaw')->utc());
        $this->makePost('09:00');
        $this->makePost('13:00');
        $this->makePost('19:00', 'approved');

        $r = app(SocialReminder::class);
        $this->assertSame(2, $r->morning());
        Mail::assertSent(SocialReminderMail::class, fn ($m) => $m->kind === 'morning' && $m->posts->count() === 2 && $m->hasTo('sklep@example.test'));

        // 08:05 — post na 09:00 za mniej niż 60 min
        Carbon::setTestNow(Carbon::parse('2026-12-18 08:05', 'Europe/Warsaw')->utc());
        $this->assertSame(1, $r->soon());
        $this->assertSame(0, $r->soon()); // drugi raz już nie
        Mail::assertSent(SocialReminderMail::class, fn ($m) => $m->kind === 'soon' && $m->posts->first()->title === 'Fotel 09:00');
    }

    public function test_no_reminders_without_mail_or_when_disabled(): void
    {
        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 08:05', 'Europe/Warsaw')->utc());
        SocialSetting::current()->update(['enabled' => true, 'require_approval' => true]);
        $this->makePost('09:00');
        config(['mail.default' => 'log']);
        $this->assertSame(0, app(SocialReminder::class)->soon());

        $this->configureMail();
        SocialSetting::current()->update(['reminder_mail' => false]);
        $this->assertSame(0, app(SocialReminder::class)->soon());
        Mail::assertNothingSent();
    }

    public function test_settings_form_saves_reminder_options(): void
    {
        $this->withSession(['admin_authenticated' => true]);
        $this->get(route('social.index'))->assertOk()->assertSee('Przypominaj e-mailem');
        $this->post(route('social.settings'), [
            'post_times' => '09:00, 13:00, 19:00', 'prepare_time' => '07:00', 'min_stock' => 4, 'repeat_days' => 30,
            'free_shipping_from' => 200, 'store_url' => 'https://nelhome.pl', 'enabled' => '1', 'require_approval' => '1',
            'reminder_minutes' => 30,
        ])->assertRedirect();
        $s = SocialSetting::current();
        $this->assertFalse($s->reminder_mail);
        $this->assertSame(30, $s->reminder_minutes);
    }
}
