<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * claims.margin_rate 정밀도(2026-12-02 Jin) — ERP /settlements margin_rate 는 비율(0.0347 = 3.47%)인데
 * decimal(8,2) 라 0.03 으로 잘려 저장됐다. 기존 행은 [ERP 다시 불러오기]를 누르면 제 값으로 다시 찬다.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->decimal('margin_rate', 10, 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('claims', function (Blueprint $table) {
            $table->decimal('margin_rate', 8, 2)->nullable()->change();
        });
    }
};
