<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional contact email for staff/admin users.
     *
     * The original users.email column was renamed to username
     * (see 2025_08_03_165737_add_security_question_to_users_table);
     * this adds back a real email address used for notifications.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->after('username');
            // The email->username rename left 'users_email_unique' on the
            // username column, so this index needs its own name.
            $table->unique('email', 'users_contact_email_unique');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_contact_email_unique');
            $table->dropColumn('email');
        });
    }
};
