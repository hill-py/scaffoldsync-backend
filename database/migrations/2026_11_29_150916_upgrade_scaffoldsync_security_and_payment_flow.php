<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Tambah kolom gambar pada tabel barang
        Schema::table('barang', function (Blueprint $table) {
            if (! Schema::hasColumn('barang', 'gambar')) {
                $table->string('gambar')->nullable()->after('kategori');
            }
        });

        // 2. Perbarui tabel pembayaran untuk bukti bayar & verifikasi admin
        Schema::table('pembayaran', function (Blueprint $table) {
            if (! Schema::hasColumn('pembayaran', 'bukti_bayar')) {
                $table->string('bukti_bayar')->nullable()->after('metode');
            }
            if (! Schema::hasColumn('pembayaran', 'status')) {
                $table->string('status', 30)->default('menunggu_verifikasi')->after('bukti_bayar');
            }
            if (! Schema::hasColumn('pembayaran', 'verified_by')) {
                $table->unsignedBigInteger('verified_by')->nullable()->after('status');
            }
            if (! Schema::hasColumn('pembayaran', 'verified_at')) {
                $table->timestamp('verified_at')->nullable()->after('verified_by');
            }
        });

        // Ubah enum/tipe metode pembayaran agar mendukung qris, transfer, cash (khusus MySQL/MariaDB)
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE pembayaran MODIFY COLUMN metode VARCHAR(30) NOT NULL");
            DB::statement("ALTER TABLE invoice MODIFY COLUMN status VARCHAR(30) NOT NULL DEFAULT 'belum_lunas'");
            DB::statement("ALTER TABLE pesanan MODIFY COLUMN status VARCHAR(40) NOT NULL DEFAULT 'menunggu_pembayaran'");
        }

        // 3. Tabel Log Lokasi Login Mobile (Geolocator)
        if (! Schema::hasTable('login_logs')) {
            Schema::create('login_logs', function (Blueprint $table) {
                $table->id('id_log');
                $table->unsignedBigInteger('id_user');
                $table->decimal('latitude', 10, 7)->nullable();
                $table->decimal('longitude', 10, 7)->nullable();
                $table->string('device_info', 150)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamp('logged_in_at')->useCurrent();

                $table->foreign('id_user')->references('id_user')->on('users')->onDelete('cascade');
            });
        }

        // 4. Tabel OTP SMTP (Registrasi & Reset Password)
        if (! Schema::hasTable('otp_codes')) {
            Schema::create('otp_codes', function (Blueprint $table) {
                $table->id('id_otp');
                $table->string('email', 150)->index();
                $table->string('code', 10);
                $table->string('type', 30); // register | reset_password
                $table->timestamp('expires_at');
                $table->timestamp('used_at')->nullable();
                $table->timestamps();
            });
        }

        // 5. Tabel Pengaturan Rekening & QRIS Perusahaan (Dikelola Admin)
        if (! Schema::hasTable('payment_settings')) {
            Schema::create('payment_settings', function (Blueprint $table) {
                $table->id();
                $table->string('bank_name', 100)->default('Bank BCA');
                $table->string('account_number', 50)->default('1234567890');
                $table->string('account_name', 120)->default('PT ScaffoldSync Indonesia');
                $table->string('qris_image')->nullable();
                $table->timestamps();
            });

            DB::table('payment_settings')->insert([
                'bank_name' => 'Bank BCA',
                'account_number' => '8820192837',
                'account_name' => 'PT ScaffoldSync Indonesia',
                'qris_image' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_settings');
        Schema::dropIfExists('otp_codes');
        Schema::dropIfExists('login_logs');
    }
};
