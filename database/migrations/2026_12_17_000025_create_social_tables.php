<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Ustawienia agenta postów na Facebooka i Instagram (jeden wiersz, id = 1).
        Schema::create('social_settings', function (Blueprint $table): void {
            $table->id();
            $table->boolean('enabled')->default(true);                       // codzienne przygotowanie postów
            $table->string('post_times', 64)->default('09:00, 13:00, 19:00'); // godziny publikacji (czas polski)
            $table->string('prepare_time', 5)->default('07:00');              // kiedy agent przygotowuje posty na dziś
            $table->boolean('require_approval')->default(true);               // posty czekają na „Zatwierdź”
            $table->unsignedSmallInteger('min_stock')->default(4);            // stan > 3
            $table->unsignedSmallInteger('repeat_days')->default(30);         // ten sam produkt nie wcześniej niż po N dniach
            $table->unsignedSmallInteger('free_shipping_from')->default(200); // zł, 0 = nie wspominaj
            $table->string('store_url', 191)->default('https://nelhome.pl');
            $table->string('hashtags', 500)->default('#nelhome #meble #wnetrza #dom #inspiracje #urzadzaniewnetrz');
            $table->timestamp('prepare_requested_at')->nullable();            // przycisk „Przygotuj posty teraz”
            $table->timestamp('last_prepared_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });

        Schema::create('social_posts', function (Blueprint $table): void {
            $table->id();
            $table->date('post_date')->index();
            $table->timestamp('scheduled_for')->nullable();
            // pending (czeka na akceptację) | approved | skipped | replaced | expired | published | failed
            $table->string('status', 16)->default('pending')->index();
            $table->string('shopify_product_id', 64)->index();
            $table->string('handle', 255);
            $table->string('title', 500);
            $table->string('product_type', 255)->nullable();
            $table->text('product_description')->nullable();   // do ponownego napisania treści
            $table->string('supplier', 16)->nullable();
            $table->decimal('price', 10, 2);
            $table->decimal('compare_at_price', 10, 2)->nullable();
            $table->unsignedInteger('stock')->default(0);
            $table->decimal('markup_percent', 6, 1)->nullable();
            $table->decimal('score', 8, 2)->default(0);
            $table->string('reason', 500)->nullable();          // dlaczego agent wybrał ten produkt
            $table->string('source_image_url', 1000)->nullable();
            $table->string('image_token', 64)->nullable()->unique(); // publiczny adres grafiki (Meta pobiera ją sama)
            $table->text('caption')->nullable();                // treść posta bez linku
            $table->string('hashtags', 500)->nullable();
            $table->decimal('cost_pln', 8, 4)->default(0);
            $table->string('facebook_post_id', 128)->nullable();
            $table->string('instagram_media_id', 128)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('social_posts');
        Schema::dropIfExists('social_settings');
    }
};
