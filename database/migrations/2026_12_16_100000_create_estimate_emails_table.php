<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Emailing estimates: a row per send with the customer's answer, if they gave
 * one through its link, and the default message such an email starts from (a
 * customer's own, else the organization's; null uses the built-in text).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estimate_emails', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('estimate_id')->constrained()->cascadeOnDelete();
            // Who sent it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Comma-separated addresses.
            $table->text('sent_to');
            $table->text('cc')->nullable();
            $table->text('bcc')->nullable();
            $table->string('subject');
            // SHA-256 of the token in the emailed link; null once revoked.
            $table->string('token_hash', 64)->nullable();

            $table->string('response', 20)->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->string('responder_name')->nullable();
            $table->text('response_note')->nullable();
            // The total on the page when they answered.
            $table->bigInteger('response_total_cents')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'token_hash']);
        });

        Schema::table('contacts', function (Blueprint $table) {
            $table->text('estimate_email_message')->nullable()->after('invoice_email_message');
        });

        Schema::table('invoice_settings', function (Blueprint $table) {
            $table->text('estimate_email_default_message')->nullable()->after('email_default_message');
        });
    }

    public function down(): void
    {
        Schema::table('invoice_settings', fn (Blueprint $table) => $table->dropColumn('estimate_email_default_message'));
        Schema::table('contacts', fn (Blueprint $table) => $table->dropColumn('estimate_email_message'));
        Schema::dropIfExists('estimate_emails');
    }
};
