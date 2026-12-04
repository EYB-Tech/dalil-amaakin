<?php

namespace App\Http\Controllers\Api\Admin;

use App\Enums\InvoiceStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\BusinessAccount;
use App\Models\Invoice;
use App\Models\Place;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Manual billing (PRD section 14: payment is manual in phase 1). An admin issues an invoice, then records that it
 * was paid or voids it. No gateway, no card data, and nothing here changes a badge or a tier: money and badges are
 * separate decisions. Every step is audited with before and after.
 */
class InvoiceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['nullable', Rule::in(InvoiceStatus::values())],
            'business_account_id' => ['nullable', 'integer'],
        ]);

        $q = Invoice::query()->with('businessAccount:id,display_name')->orderByDesc('id');
        if (! empty($data['status'])) {
            $q->where('status', $data['status']);
        }
        if (! empty($data['business_account_id'])) {
            $q->where('business_account_id', $data['business_account_id']);
        }

        return response()->json(['data' => $q->limit(200)->get()->map(fn (Invoice $i) => $i->toPublic() + [
            'display_name' => $i->businessAccount?->display_name,
        ])]);
    }

    /** Accounts an invoice can be issued to, with their places, so the admin picks by name. */
    public function accounts(): JsonResponse
    {
        $rows = BusinessAccount::query()->orderBy('display_name')->limit(500)->get(['id', 'display_name']);
        $places = Place::query()->whereIn('claimed_business_account_id', $rows->pluck('id'))->get(['id', 'name', 'claimed_business_account_id'])->groupBy('claimed_business_account_id');

        return response()->json(['data' => $rows->map(fn ($a) => [
            'id' => $a->id, 'display_name' => $a->display_name,
            'places' => ($places[$a->id] ?? collect())->map(fn ($p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ])]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'business_account_id' => ['required', 'integer', 'exists:business_accounts,id'],
            'place_id' => ['nullable', 'integer', 'exists:places,id'],
            // Piasters, so there are no decimals to get wrong. 1 to 100,000,000 (one million pounds).
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000'],
            'description' => ['required', 'string', 'max:255'],
            'due_date' => ['nullable', 'date', 'after_or_equal:today'],
        ]);

        if (! empty($data['place_id'])) {
            $place = Place::findOrFail($data['place_id']);
            abort_unless((int) $place->claimed_business_account_id === (int) $data['business_account_id'], 422, 'The place does not belong to this account.');
        }

        $invoice = Invoice::create($data + ['status' => InvoiceStatus::Issued, 'issued_by' => $request->user()->id, 'issued_at' => now()])->refresh();
        $audit->record('invoice.issued', $request->user(), $invoice, null, $invoice->toPublic());

        return response()->json($invoice->toPublic(), 201);
    }

    public function paid(Request $request, Invoice $invoice, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate([
            'payment_method' => ['required', Rule::in(PaymentMethod::values())],
            // A card number must never end up in a free-text field.
            'payment_reference' => ['nullable', 'string', 'max:120', 'not_regex:/(\d[ -]?){13,19}/'],
        ]);

        return DB::transaction(function () use ($request, $invoice, $data, $audit) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === InvoiceStatus::Issued, 422, 'Only an issued invoice can be marked paid.');

            $before = $locked->toPublic();
            $locked->forceFill([
                'status' => InvoiceStatus::Paid,
                'payment_method' => $data['payment_method'],
                'payment_reference' => $data['payment_reference'] ?? null,
                'paid_recorded_by' => $request->user()->id,
                'paid_at' => now(),
            ])->save();
            $audit->record('invoice.paid', $request->user(), $locked, $before, $locked->toPublic());

            return response()->json($locked->toPublic());
        });
    }

    public function void(Request $request, Invoice $invoice, AuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);

        return DB::transaction(function () use ($request, $invoice, $data, $audit) {
            $locked = Invoice::whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === InvoiceStatus::Issued, 422, 'Only an issued invoice can be voided. A paid invoice stays on record.');

            $before = $locked->toPublic();
            $locked->forceFill([
                'status' => InvoiceStatus::Void,
                'void_reason' => $data['reason'],
                'voided_by' => $request->user()->id,
                'voided_at' => now(),
            ])->save();
            $audit->record('invoice.voided', $request->user(), $locked, $before, $locked->toPublic());

            return response()->json($locked->toPublic());
        });
    }

    /** The owner's own invoices, read only. */
    public function mine(Request $request): JsonResponse
    {
        $account = BusinessAccount::where('user_id', $request->user()->id)->first();
        $rows = $account ? Invoice::where('business_account_id', $account->id)->orderByDesc('id')->limit(100)->get() : collect();

        return response()->json(['data' => $rows->map(fn (Invoice $i) => collect($i->toPublic())->except(['business_account_id'])->all())]);
    }
}
