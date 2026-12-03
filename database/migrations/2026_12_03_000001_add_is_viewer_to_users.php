<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** 👁️ 뷰어(읽기 전용) 표시 — 최고관리자 계정에만 뜻이 있다(Jin 2026-12-03, ERP `users.is_viewer` 미러). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_viewer')->default(false)->after('approval_title');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_viewer');
        });
    }
};
