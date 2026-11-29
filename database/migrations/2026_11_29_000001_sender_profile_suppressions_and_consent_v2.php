<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Site review 2026-11-29:
 * - agents.brokerage_address: CASL wants a mailing address with the sender's identity.
 * - sms_suppressions: a keyed hash of a number whose owner replied DELETE. The person's
 *   details are erased, but the "never text this number" fact has to outlive them.
 * - consent_texts: wording v2 (sender identity in the text, listing link only) and the
 *   separate optional wording for future contact. Both are drafts until a lawyer signs
 *   off; a new version is a new row, never an edit.
 */
return new class extends Migration
{
    private const SMS_BODY = 'Text me the listing link. I agree to receive one text message from {agent_name}, {brokerage}, {agent_address}, {agent_phone}, with the link to this property. Message and data rates may apply. I can withdraw my consent at any time by replying STOP.';

    private const MARKETING_BODY = 'Keep me posted. I also agree that {agent_name}, {brokerage}, {agent_address}, {agent_phone}, may text and email me about future listings and open houses. I can withdraw my consent at any time by replying STOP or using the unsubscribe link.';

    public function up(): void
    {
        Schema::table('agents', function (Blueprint $table) {
            $table->string('brokerage_address', 255)->nullable()->after('brokerage_name');
        });

        Schema::create('sms_suppressions', function (Blueprint $table) {
            $table->engine = 'InnoDB';
            $table->charset = 'utf8mb4';
            $table->integer('id', true);
            $table->char('phone_hash', 64)->unique();
            $table->string('reason', 20)->default('delete');
            $table->dateTime('created_at')->useCurrent();
        });

        // Tests build their own consent wording; a fixed "current" row would hijack theirs.
        if (app()->runningUnitTests()) {
            return;
        }

        $now = now();

        foreach (['v2-draft' => self::SMS_BODY, 'marketing-v1-draft' => self::MARKETING_BODY] as $version => $body) {
            if (! DB::table('consent_texts')->where('version', $version)->exists()) {
                DB::table('consent_texts')->insert(['version' => $version, 'body' => $body, 'effective_from' => $now]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_suppressions');

        Schema::table('agents', function (Blueprint $table) {
            $table->dropColumn('brokerage_address');
        });
    }
};
