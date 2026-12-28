<?php

use App\Http\Controllers\AllegroController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DropXlController;
use App\Http\Controllers\GoogleController;
use App\Http\Controllers\PriceApprovalController;
use App\Http\Controllers\ProductHistoryController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SeoController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SocialController;
use App\Http\Controllers\SyncController;
use App\Http\Controllers\TrendController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest.admin')->group(function () {
    Route::get('/login', [AuthController::class, 'show'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
});

// Grafiki postów — publicznie (Facebook i Instagram pobierają obraz z adresu), adres to losowy 40-znakowy klucz.
Route::get('/social/obraz/{token}.jpg', [SocialController::class, 'image'])
    ->where('token', '[A-Za-z0-9]{40}')->name('social.image');

// Opis aplikacji wymagany przez Allegro w nagłówku każdego zapytania (User-Agent).
Route::view('/allegro-info', 'allegro.info')->name('allegro.info');

Route::middleware('admin')->group(function () {
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');

    Route::get('/sync', [SyncController::class, 'index'])->name('sync.index');
    Route::post('/sync/run', [SyncController::class, 'runNow'])->name('sync.run');
    Route::post('/sync/upload', [SyncController::class, 'upload'])->name('sync.upload');
    Route::post('/sync/test', [SyncController::class, 'testDownload'])->name('sync.test');

    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/{run}', [ReportController::class, 'show'])->name('reports.show');
    Route::get('/reports/{run}/export', [ReportController::class, 'export'])->name('reports.export');

    // Ceny — raport dużych zmian (informacyjny)
    Route::get('/prices', [PriceApprovalController::class, 'index'])->name('prices.index');
    Route::post('/prices/clear', [PriceApprovalController::class, 'clear'])->name('prices.clear');

    // Historia produktu
    Route::get('/history', [ProductHistoryController::class, 'index'])->name('history.index');

    Route::get('/settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::get('/ustawienia', [SettingsController::class, 'general'])->name('settings.general');
    Route::post('/ustawienia/kanaly', [SettingsController::class, 'saveChannels'])->name('settings.channels');
    Route::post('/ustawienia/poczta', [SettingsController::class, 'saveMail'])->name('settings.mail');
    Route::post('/ustawienia/poczta/test', [SettingsController::class, 'testMail'])->name('settings.mailtest');
    Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');
    Route::post('/settings/preview-price', [SettingsController::class, 'previewPrice'])->name('settings.preview');

    // DropXL — katalog i wybór kategorii (bez zapisów do Shopify)
    Route::get('/dropxl', [DropXlController::class, 'index'])->name('dropxl.index');
    Route::post('/dropxl/kategorie', [DropXlController::class, 'saveSelection'])->name('dropxl.selection');
    Route::post('/dropxl/synchronizuj', [DropXlController::class, 'sync'])->name('dropxl.sync');
    Route::get('/dropxl/postep', [DropXlController::class, 'status'])->name('dropxl.status');
    Route::post('/dropxl/anuluj', [DropXlController::class, 'cancel'])->name('dropxl.cancel');
    Route::post('/dropxl/zrodlo', [DropXlController::class, 'saveSources'])->name('dropxl.sources');
    Route::post('/dropxl/gpsr', [DropXlController::class, 'saveGpsr'])->name('dropxl.gpsr');
    Route::post('/dropxl/produkty/wybor', [DropXlController::class, 'savePicks'])->name('dropxl.picks');
    Route::post('/dropxl/produkty/zaznacz-filtr', [DropXlController::class, 'pickFiltered'])->name('dropxl.picks.filtered');
    Route::get('/dropxl/produkty', [DropXlController::class, 'products'])->name('dropxl.products');
    Route::get('/dropxl/import', [DropXlController::class, 'import'])->name('dropxl.import');
    Route::post('/dropxl/import', [DropXlController::class, 'runImport'])->name('dropxl.import.run');
    Route::post('/dropxl/import/kolekcje', [DropXlController::class, 'saveCollections'])->name('dropxl.import.collections');
    Route::post('/dropxl/import/uzupelnij', [DropXlController::class, 'repairImported'])->name('dropxl.import.repair');
    Route::post('/dropxl/import/tryb', [DropXlController::class, 'saveImportMode'])->name('dropxl.import.mode');
    Route::post('/dropxl/stany/czestotliwosc', [DropXlController::class, 'saveOfferInterval'])->name('dropxl.offer.interval');
    Route::get('/dropxl/stany/postep', [DropXlController::class, 'offerStatus'])->name('dropxl.offer.status');
    Route::post('/dropxl/stany', [DropXlController::class, 'runOffer'])->name('dropxl.offer');
    Route::post('/dropxl/import/krok', [DropXlController::class, 'importStep'])->name('dropxl.import.step');
    Route::post('/dropxl/produkty/cena', [DropXlController::class, 'savePriceRule'])->name('dropxl.price.rule');
    Route::post('/dropxl/produkty/wybor-jeden', [DropXlController::class, 'togglePick'])->name('dropxl.picks.toggle');
    Route::post('/dropxl/import/stop', [DropXlController::class, 'cancelImport'])->name('dropxl.import.cancel');
    Route::post('/dropxl/import/status-nowych', [DropXlController::class, 'saveNewStatus'])->name('dropxl.import.newstatus');
    Route::post('/dropxl/import/aktywuj', [DropXlController::class, 'activateImported'])->name('dropxl.import.activate');
    Route::get('/dropxl/raporty', [DropXlController::class, 'reports'])->name('dropxl.reports');
    Route::get('/dropxl/raporty/{report}', [DropXlController::class, 'report'])->name('dropxl.report');
    Route::get('/dropxl/import/postep', [DropXlController::class, 'importStatus'])->name('dropxl.import.status');
    Route::get('/dropxl/ceny', [DropXlController::class, 'prices'])->name('dropxl.prices');
    Route::post('/dropxl/ceny', [DropXlController::class, 'savePrices'])->name('dropxl.prices.save');

    // Agent trendów zakupowych — raporty (tylko odczyt danych; produkty trafiają jedynie do wyboru DropXL)
    Route::get('/trendy', [TrendController::class, 'index'])->name('trends.index');
    Route::post('/trendy/odswiez', [TrendController::class, 'refresh'])->name('trends.refresh');
    Route::get('/trendy/postep', [TrendController::class, 'status'])->name('trends.status');
    Route::post('/trendy/wybor', [TrendController::class, 'pick'])->name('trends.pick');
    Route::post('/trendy/ustawienia', [TrendController::class, 'saveSettings'])->name('trends.settings');
    Route::post('/trendy/test-email', [TrendController::class, 'testMail'])->name('trends.testmail');

    // Połączenie z Google (Merchant Center + Search Console) — tylko odczyt
    Route::post('/google/klient', [GoogleController::class, 'saveClient'])->name('google.client');
    Route::post('/google/polacz', [GoogleController::class, 'connect'])->name('google.connect');
    Route::get('/google/callback', [GoogleController::class, 'callback'])->name('google.callback');
    Route::post('/google/wybor', [GoogleController::class, 'saveTargets'])->name('google.targets');
    Route::post('/google/odlacz', [GoogleController::class, 'disconnect'])->name('google.disconnect');

    // Agent postów na Facebooka i Instagram — etap 1: przygotowanie i akceptacja (bez publikacji)
    Route::get('/social', [SocialController::class, 'index'])->name('social.index');
    Route::post('/social/przygotuj', [SocialController::class, 'prepare'])->name('social.prepare');
    Route::get('/social/postep', [SocialController::class, 'status'])->name('social.status');
    Route::post('/social/ustawienia', [SocialController::class, 'saveSettings'])->name('social.settings');
    Route::post('/social/meta/token', [SocialController::class, 'metaToken'])->name('social.meta.token');
    Route::post('/social/meta/strona', [SocialController::class, 'metaPage'])->name('social.meta.page');
    Route::post('/social/meta/odlacz', [SocialController::class, 'metaDisconnect'])->name('social.meta.disconnect');
    Route::post('/social/meta/publikacja', [SocialController::class, 'metaPublishing'])->name('social.meta.publishing');
    Route::post('/social/{post}/opublikuj', [SocialController::class, 'publishNow'])->name('social.publish');
    Route::post('/social/{post}/tresc', [SocialController::class, 'update'])->name('social.update');
    Route::post('/social/{post}/zatwierdz', [SocialController::class, 'approve'])->name('social.approve');
    Route::post('/social/{post}/cofnij-zatwierdzenie', [SocialController::class, 'unapprove'])->name('social.unapprove');
    Route::post('/social/{post}/pomin', [SocialController::class, 'skip'])->name('social.skip');
    Route::post('/social/{post}/zamien', [SocialController::class, 'replace'])->name('social.replace');
    Route::post('/social/{post}/nowa-ramka', [SocialController::class, 'reframe'])->name('social.reframe');
    Route::post('/social/{post}/nowa-tresc', [SocialController::class, 'rewrite'])->name('social.rewrite');

    // Agent SEO: audyt sklepu i propozycje; zapis w Shopify dopiero po zatwierdzeniu
    Route::get('/seo', [SeoController::class, 'index'])->name('seo.index');
    Route::post('/seo/sprawdz', [SeoController::class, 'run'])->name('seo.run');
    Route::get('/seo/postep', [SeoController::class, 'status'])->name('seo.status');
    Route::post('/seo/ustawienia', [SeoController::class, 'saveSettings'])->name('seo.settings');
    Route::post('/seo/{proposal}/zatwierdz', [SeoController::class, 'approve'])->name('seo.approve');
    Route::post('/seo/{proposal}/odrzuc', [SeoController::class, 'reject'])->name('seo.reject');
    Route::post('/seo/{proposal}/cofnij', [SeoController::class, 'revert'])->name('seo.revert');

    // Allegro — oferty z produktów sklepu, stany i ceny, zamówienia do Shopify
    Route::get('/allegro', [AllegroController::class, 'index'])->name('allegro.index');
    Route::post('/allegro/klient', [AllegroController::class, 'saveClient'])->name('allegro.client');
    Route::post('/allegro/polacz', [AllegroController::class, 'connect'])->name('allegro.connect');
    Route::get('/allegro/callback', [AllegroController::class, 'callback'])->name('allegro.callback');
    Route::post('/allegro/odlacz', [AllegroController::class, 'disconnect'])->name('allegro.disconnect');
    Route::post('/allegro/ustawienia', [AllegroController::class, 'saveSettings'])->name('allegro.settings');
    Route::post('/allegro/automat', [AllegroController::class, 'saveAutomation'])->name('allegro.automation');
    Route::post('/allegro/aktualizuj', [AllegroController::class, 'requestSync'])->name('allegro.sync');
    Route::post('/allegro/produkty', [AllegroController::class, 'addProducts'])->name('allegro.products.add');
    Route::get('/allegro/wybierz', [AllegroController::class, 'browse'])->name('allegro.browse');
    Route::get('/allegro/zagranica', [AllegroController::class, 'foreign'])->name('allegro.foreign');
    Route::post('/allegro/zagranica', [AllegroController::class, 'saveForeign'])->name('allegro.foreign.save');
    Route::get('/allegro/zatrzymane', [AllegroController::class, 'review'])->name('allegro.review');
    Route::post('/allegro/zatrzymane', [AllegroController::class, 'saveReview'])->name('allegro.review.save');
    Route::get('/allegro/produkty/{offer}/napraw', [AllegroController::class, 'fix'])->name('allegro.products.fix');
    Route::post('/allegro/produkty/{offer}/napraw', [AllegroController::class, 'saveFix'])->name('allegro.products.fix.save');
    Route::post('/allegro/produkty/akcja', [AllegroController::class, 'bulk'])->name('allegro.products.bulk');
    Route::post('/allegro/produkty/{offer}', [AllegroController::class, 'updateProduct'])->name('allegro.products.update');
});
