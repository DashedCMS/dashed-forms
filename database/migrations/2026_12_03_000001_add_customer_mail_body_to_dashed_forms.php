<?php

use Illuminate\Support\Facades\Schema;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Migrations\Migration;

return new class () extends Migration {
    /**
     * A form can carry its own confirmation mail text, replacing the shared
     * e-mail template, so a newsletter signup does not promise a call back.
     */
    public function up(): void
    {
        Schema::table('dashed__forms', function (Blueprint $table) {
            if (! Schema::hasColumn('dashed__forms', 'customer_mail_body')) {
                $table->json('customer_mail_body')->nullable();
            }
            if (! Schema::hasColumn('dashed__forms', 'customer_mail_include_submission')) {
                $table->boolean('customer_mail_include_submission')->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('dashed__forms', function (Blueprint $table) {
            foreach (['customer_mail_body', 'customer_mail_include_submission'] as $column) {
                if (Schema::hasColumn('dashed__forms', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
