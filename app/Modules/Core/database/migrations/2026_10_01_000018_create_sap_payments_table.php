<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SAP incoming payments applied to invoices (ORCT + RCT2), from the robot's
 * recaudos batch of each company: one row per payment line, kept and
 * updated batch after batch (ImportSapPayments). Read through
 * InvoicePayments.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sap_payments', function (Blueprint $table) {
            $table->id();
            // CompanyCode value.
            $table->string('company', 3);
            // ORCT.DocEntry and RCT2.InvoiceId: the natural key, with the company.
            $table->unsignedBigInteger('payment_entry');
            $table->unsignedInteger('line');
            // ORCT.DocNum.
            $table->unsignedBigInteger('payment_number');
            // ORCT.DocDate, a calendar day in Bogotá.
            $table->date('paid_on');
            $table->boolean('cancelled');
            // OINV.DocNum, as invoices.document_number; null when SAP sent none.
            $table->string('invoice_number', 30)->nullable();
            $table->string('client_code', 50);
            // RCT2.SumApplied, VAT included.
            $table->decimal('applied_amount', 18, 2);
            // ORCT.CreateDate and CreateTS, in Bogotá wall time ("Y-m-d H:i:s");
            // null when SAP did not send them.
            $table->dateTime('sap_created_at')->nullable();
            // The Ingesta load that last wrote the row: an older one never overwrites it.
            $table->unsignedBigInteger('load_id');
            $table->timestamps();

            $table->unique(['company', 'payment_entry', 'line']);
            $table->index(['company', 'invoice_number', 'paid_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sap_payments');
    }
};
