<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keyed hashes of the deleted account's phone and email (UserDeleteRequest::hashPhone/hashEmail),
 * so they can be recognised when they sign up again without keeping the values themselves.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_delete_requests', function (Blueprint $table) {
            $table->string('phone_hash', 64)->nullable()->index()->after('user_id');
            $table->string('email_hash', 64)->nullable()->index()->after('phone_hash');
        });
    }

    public function down(): void
    {
        Schema::table('user_delete_requests', function (Blueprint $table) {
            $table->dropColumn(['phone_hash', 'email_hash']);
        });
    }
};
