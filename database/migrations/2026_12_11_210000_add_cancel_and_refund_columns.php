<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE jadwal MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'terjadwal'");

        Schema::table('pesanan', function (Blueprint $table) {
            if (! Schema::hasColumn('pesanan', 'alasan_batal')) {
                $table->text('alasan_batal')->nullable()->after('status');
            }
            if (! Schema::hasColumn('pesanan', 'status_refund')) {
                $table->string('status_refund', 30)->nullable()->after('alasan_batal');
            }
            if (! Schema::hasColumn('pesanan', 'nominal_refund')) {
                $table->decimal('nominal_refund', 15, 2)->default(0)->after('status_refund');
            }
            if (! Schema::hasColumn('pesanan', 'catatan_refund')) {
                $table->text('catatan_refund')->nullable()->after('nominal_refund');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pesanan', function (Blueprint $table) {
            $table->dropColumn(['alasan_batal', 'status_refund', 'nominal_refund', 'catatan_refund']);
        });
    }
};
