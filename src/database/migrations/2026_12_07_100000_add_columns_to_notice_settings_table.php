<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Colunas da tabela {{lista}} do e-mail: [{field, label}] na ordem escolhida; nulo vale o padrão de NoticeFields. */
    public function up(): void
    {
        Schema::table('notice_settings', function (Blueprint $table) {
            $table->json('columns')->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('notice_settings', function (Blueprint $table) {
            $table->dropColumn('columns');
        });
    }
};
