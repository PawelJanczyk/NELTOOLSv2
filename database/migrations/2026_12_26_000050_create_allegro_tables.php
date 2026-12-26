<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Połączenie z Allegro i ustawienia — jeden wiersz, id = 1. Sekrety szyfrowane kluczem aplikacji.
        Schema::create('allegro_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('client_id', 191)->nullable();
            $table->text('client_secret')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('access_expires_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->string('account_login', 191)->nullable();
            $table->text('last_error')->nullable();

            $table->decimal('price_percent', 5, 2)->default(10); // o ile drożej niż w sklepie
            $table->string('rounding_mode', 20)->default('ending_099');
            $table->unsignedInteger('stock_reserve')->default(2); // tyle sztuk nie pokazujemy na Allegro
            $table->decimal('vat_percent', 5, 2)->default(23);
            $table->string('content_source', 10)->default('shop'); // shop | catalog
            $table->string('shipping_rates_id', 64)->nullable();
            $table->string('handling_time', 10)->default('P2D');
            $table->string('return_policy_id', 64)->nullable();
            $table->string('implied_warranty_id', 64)->nullable();
            $table->text('gpsr')->nullable(); // JSON: dostawca => {producer, person, safety}

            $table->boolean('sync_enabled')->default(false);   // automat stanów i cen
            $table->boolean('orders_enabled')->default(false); // zamówienia do Shopify
            $table->timestamp('orders_since')->nullable();
            $table->timestamp('orders_checked_at')->nullable();
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('last_run_at')->nullable();
            $table->text('last_run_message')->nullable();
            $table->timestamps();
        });

        Schema::create('allegro_offers', function (Blueprint $table): void {
            $table->id();
            $table->string('sku', 100)->unique();
            $table->string('ean', 20)->nullable();
            $table->string('shopify_product_id', 100);
            $table->string('shopify_variant_id', 100);
            $table->string('title', 500);
            $table->text('image')->nullable();
            $table->string('supplier', 50)->nullable();
            $table->decimal('shop_price', 10, 2)->nullable();
            $table->integer('shop_stock')->default(0);
            $table->decimal('price_percent', 5, 2)->nullable(); // własny procent produktu
            $table->decimal('fixed_price', 10, 2)->nullable();  // stała cena na Allegro
            $table->string('product_id', 64)->nullable();       // produkt w katalogu Allegro
            $table->text('candidates')->nullable();             // JSON: produkty z katalogu o tym EAN
            // matching | no_match | ready | queued | listed | error
            $table->string('status', 20)->default('matching')->index();
            $table->string('publish_as', 10)->nullable();       // INACTIVE | ACTIVE | ENDED
            $table->string('allegro_offer_id', 32)->nullable()->index();
            $table->string('allegro_status', 20)->nullable();
            $table->string('ended_by', 30)->nullable();
            $table->decimal('sent_price', 10, 2)->nullable();
            $table->integer('sent_stock')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });

        // Bez danych adresowych kupujących — te są tylko w Allegro i w zamówieniu Shopify.
        Schema::create('allegro_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('checkout_id', 64)->unique();
            $table->string('status', 20)->default('creating')->index(); // creating | created | error | cancelled
            $table->decimal('total', 10, 2)->nullable();
            $table->text('items')->nullable();
            $table->string('shopify_order_id', 100)->nullable();
            $table->string('shopify_order_name', 50)->nullable();
            $table->text('message')->nullable();
            $table->timestamp('bought_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('allegro_orders');
        Schema::dropIfExists('allegro_offers');
        Schema::dropIfExists('allegro_settings');
    }
};
