<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The automatic "order placed" chat message for this order (idempotency + "Chat with seller" link). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('conversation_id')->nullable()->after('payment_transaction_id')->constrained()->nullOnDelete();
            $table->foreignId('chat_message_id')->nullable()->after('conversation_id')->constrained('messages')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('chat_message_id');
            $table->dropConstrainedForeignId('conversation_id');
        });
    }
};
