<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sync_settings', function (Blueprint $table): void {
            // Próg zmiany ceny (%), powyżej którego cena wymaga ręcznej akceptacji.
            $table->decimal('price_change_approval_threshold', 5, 2)->default(10.00)->after('price_mode_existing');
            // Automatyczne tworzenie/przypisywanie kolekcji z kategorii pliku.
            $table->boolean('create_collections')->default(true)->after('add_new_products');
            // Automatyczne przypisanie kategorii taksonomii Shopify.
            $table->boolean('auto_taxonomy')->default(true)->after('create_collections');
            // Zapis meta title / meta description do pól SEO Shopify.
            $table->boolean('save_seo_meta')->default(true)->after('auto_taxonomy');
            // Tekst o terminie dostawy doklejany do opisu (pusty = nie doklejaj).
            $table->string('delivery_note')->default('Przybliżony termin dostawy: 5 dni roboczych.')->after('save_seo_meta');
        });

        // Kolejka cen do zatwierdzenia (zmiana > próg).
        Schema::create('price_approvals', function (Blueprint $table): void {
            $table->id();
            $table->string('sku')->index();
            $table->string('shopify_product_id');
            $table->string('shopify_variant_id');
            $table->string('title')->nullable();
            $table->decimal('old_price', 10, 2);
            $table->decimal('new_price', 10, 2);
            $table->decimal('change_percent', 6, 2);
            // pending | approved | rejected
            $table->string('status', 12)->default('pending')->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_approvals');
        Schema::table('sync_settings', function (Blueprint $table): void {
            $table->dropColumn([
                'price_change_approval_threshold', 'create_collections',
                'auto_taxonomy', 'save_seo_meta', 'delivery_note',
            ]);
        });
    }
};
