<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Models\Policy;
use App\Models\PolicyEvent;
use App\Models\ProductCommissionRate;
use App\Services\Commission\CommissionSnapshot;
use App\Services\Policy\PolicyVerification;
use App\Services\Policy\RenewalService;
use App\Support\PolicyPeriodLabel;
use App\Support\PolicyRiskShim;
use App\Support\ProductKind;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * @mixin Policy
 */
class PolicyResource extends JsonResource
{
    /** @return array<string,mixed> */
    public function toArray(Request $request): array
    {
        $commission = $this->commissionSnapshotPayload();

        return [
            'id' => (string) $this->id,
            'quoteNo' => $this->quote_no,
            'applicationNo' => $this->application_no,
            'jobNo' => $this->job_no,
            'policyNo' => $this->policy_no,
            'customerId' => (string) $this->customer_id,
            'productId' => (string) $this->product_id,
            'productType' => $this->product?->type,
            'productCode' => $this->product?->code,
            'productName' => $this->product?->name,
            'productCategory' => $this->product?->category,
            'productSubCategory' => $this->product?->sub_category,
            'carrierId' => (string) $this->carrier_id,
            'carrierCode' => $this->carrier?->code,
            'carrierName' => $this->carrier?->name,
            'writingAgentId' => (string) $this->writing_agent_id,
            'coverage' => (float) $this->coverage,
            'annualPremium' => (float) $this->annual_premium,
            'premiumMode' => $this->premium_mode,
            // Flat payment fields — the sectioned PolicyEdit form hydrates from
            // these exact top-level keys (see PolicyEdit hydrate()). The nested
            // `installment` block below is kept for other consumers; without
            // these flats the edit form re-hydrates to blanks after a save and
            // the payment section looks like it didn't persist.
            'paymentMethodId' => $this->payment_method_id !== null ? (int) $this->payment_method_id : null,
            'typeOfPaid' => $this->type_of_paid ?? '',
            'typeOfPaidNote' => $this->type_of_paid_note ?? '',
            'financeCompany' => $this->finance_company ?? '',
            'installmentTerm' => $this->installment_term !== null ? (int) $this->installment_term : 0,
            'mainPremium' => $this->main_premium !== null ? (float) $this->main_premium : 0.0,
            'compulsoryPremium' => $this->compulsory_premium !== null ? (float) $this->compulsory_premium : 0.0,
            'installmentMode' => $this->installment_mode,
            'firstDueInst' => $this->first_due_inst !== null ? (float) $this->first_due_inst : 0,
            'nextDueInst' => $this->next_due_inst !== null ? (float) $this->next_due_inst : 0,
            'firstDueInstDate' => $this->first_due_inst_date?->toDateString(),
            'lastDueInstDate' => $this->last_due_inst_date?->toDateString(),
            'subsidiseFromAgent' => $this->subsidise_from_agent !== null ? (float) $this->subsidise_from_agent : 0,
            'subsidiseToFinance' => $this->subsidise_to_finance !== null ? (float) $this->subsidise_to_finance : 0,
            'quoteDate' => $this->quote_date?->toDateString() ?? '',
            'appDate' => $this->app_date?->toDateString(),
            'createDate' => $this->create_date?->toDateString(),
            'effectiveDate' => $this->effective_date?->toDateString(),
            // Earliest effective_date across ALL of this customer's policies —
            // anchors the "customer tenure with InsureHub" metric shown in the
            // wizard. Null when the customer has no dated policy yet.
            'customerFirstPolicyDate' => $this->customerFirstPolicyDate(),
            'expiryDate' => $this->expiry_date?->toDateString(),
            'issueDate' => $this->issue_date?->toDateString(),
            // การได้รับกรมธรรม์ (received from carrier) + การจัดส่ง (delivered to
            // customer) tracking, surfaced flat for the wizard's received/
            // delivery section. Delivery reuses the mailing_* columns.
            'receivedDate' => $this->received_date?->toDateString(),
            'receivedNote' => $this->received_note ?? '',
            'mailingDate' => $this->mailing_date?->toDateString(),
            'mailingNote' => $this->mailing_note ?? '',
            'approvedDate' => $this->approved_date?->toDateString(),
            'approvalRef' => $this->approval_ref ?? '',
            'approvalNote' => $this->approval_note ?? '',
            'deliveryMethod' => $this->delivery_method,
            'courier' => $this->courier ?? '',
            'trackingNo' => $this->tracking_no ?? '',
            'shippedDate' => $this->shipped_date?->toDateString(),
            'deliveredDate' => $this->delivered_date?->toDateString(),
            'deliveredTo' => $this->delivered_to ?? '',
            'nextPremiumDue' => $this->next_premium_due?->toDateString(),
            'cancelDate' => $this->cancel_date?->toDateString(),
            'lapseDate' => $this->lapse_date?->toDateString(),
            'periodPaidEnd' => $this->period_paid_end?->toDateString(),
            'policyEnd' => $this->policy_end?->toDateString(),
            'policyYear' => (int) $this->policy_year,
            'customerYear' => $this->customer_year !== null ? (int) $this->customer_year : null,
            'actYear' => (int) $this->act_year,
            'newOrRenew' => $this->new_or_renew,
            'yearsOverridden' => (bool) $this->years_overridden,
            'refAppToId' => $this->ref_app_to_id !== null ? (string) $this->ref_app_to_id : null,
            'renewedFrom' => $this->renewedFrom(),
            'renewedTo' => $this->renewedTo(),
            'periodLabel' => PolicyPeriodLabel::forPolicy($this->resource),
            'freelookActive' => (bool) $this->freelook_active,
            'freelookEndDate' => $this->freelook_end_date?->format('Y-m-d') ?? $this->freelook_end_date,
            'salesChannel' => $this->sales_channel ?? 'face_to_face',
            'freelookDocSentAt' => $this->freelook_doc_sent_at?->toDateString(),
            'freelookDocSignedAt' => $this->freelook_doc_signed_at?->toDateString(),
            'freelookDocReturnedAt' => $this->freelook_doc_returned_at?->toDateString(),
            'verification' => $this->verificationPayload(),
            'status' => $this->status,
            // D9 — computed-first label: the canonical Thai label for the current
            // status code (derived from coverage dates), falling back to the
            // legacy label only when there's no computed status. The legacy label
            // goes stale (every expired policy still carried 'คุ้มครองอยู่'), and
            // the list now resolves the same way, so list and detail agree.
            'statusLabel' => \App\Models\PolicyStatusLookup::labelFor($this->status)
                ?? $this->legacyStatus?->name_th ?? $this->status,
            'statusGroup' => \App\Models\PolicyStatusLookup::groupFor($this->status)
                ?? $this->legacyStatus?->group_name_th,
            'statusNote' => $this->status_note ?? '',
            'notes' => $this->notes ?? '',
            'internalNote' => $this->internal_note ?? '',
            'notionNo' => $this->notion_no ?? '',
            // Premium breakdown — populated by the legacy importer.
            'premium' => [
                'main' => $this->main_premium !== null ? (float) $this->main_premium : null,
                // เบี้ยหลัก + Σ เบี้ยสัญญาเพิ่มเติม — the base an instalment plan must
                // split (matches InstallmentSchedule::plan()). The payment hub /
                // plan dialog use THIS, not `main` alone, so a life policy's rider
                // premiums are included in the per-งวด amount.
                'mainPlusRider' => (float) round(
                    (float) ($this->main_premium ?? 0)
                    + (float) ($this->relationLoaded('riders') ? $this->riders->sum('premium') : $this->riders()->sum('premium')),
                    2,
                ),
                'net' => $this->net_premium !== null ? (float) $this->net_premium : null,
                'dutyStamp' => $this->duty_stamp !== null ? (float) $this->duty_stamp : null,
                'vat' => $this->vat !== null ? (float) $this->vat : null,
                'compulsory' => $this->compulsory_premium !== null ? (float) $this->compulsory_premium : 0.0,
                'totalPaid' => $this->total_premium_paid !== null ? (float) $this->total_premium_paid : null,
                'netCustomerPaid' => $this->net_customer_paid !== null ? (float) $this->net_customer_paid : null,
                'check' => $this->premium_check ?? '',
            ],
            // เบี้ยเพิ่มจากสลักหลัง — total additional (pro-rata) premium recorded
            // across premium-change endorsements. Surfaced so the payment modal
            // can fold it into the amount still owed for the current period.
            'endorsementPremiumTotal' => $this->endorsementPremiumTotal(),
            // C-20: commission basis frozen onto this policy at create
            // time. `frozen` = a snapshot exists (rate is immutable to
            // later product edits). Null rates when the product carried
            // no flat rate; the wizard shows a dash.
            'commissionSnapshot' => $commission,
            // C-21: editable per-policy commission for both directions.
            // Each carries the effective rate + amount (defaulted from
            // the snapshot at creation, overridable by the operator).
            'commission' => [
                'carrierToHub' => [
                    'rate' => $this->comm_carrier_to_hub_rate !== null ? (float) $this->comm_carrier_to_hub_rate : null,
                    'amount' => $this->comm_carrier_to_hub_amount !== null ? (float) $this->comm_carrier_to_hub_amount : null,
                ],
                // OV (Override) — extra carrier→hub income (company revenue).
                'carrierToHubOv' => [
                    'rate' => $this->comm_carrier_to_hub_ov_rate !== null ? (float) $this->comm_carrier_to_hub_ov_rate : null,
                    'amount' => $this->comm_carrier_to_hub_ov_amount !== null ? (float) $this->comm_carrier_to_hub_ov_amount : null,
                ],
                'hubToAgent' => [
                    'rate' => $this->comm_hub_to_agent_rate !== null ? (float) $this->comm_hub_to_agent_rate : null,
                    'amount' => $this->comm_hub_to_agent_amount !== null ? (float) $this->comm_hub_to_agent_amount : null,
                ],
            ],
            // C-22: full per-year override vector (both directions), band form
            // yr_1..yr_5 + yr_6_up. Null = no vector override on this policy.
            'commissionOverride' => is_array($this->comm_override) ? $this->comm_override : null,
            'comRecCheck' => $this->com_rec_check ?? '',
            // Installment / payment terms.
            'installment' => [
                'term' => $this->installment_term ?? '',
                'mode' => $this->installment_mode,
                'firstDueAmount' => $this->first_due_inst !== null ? (float) $this->first_due_inst : null,
                'firstDueDate' => $this->first_due_inst_date?->toDateString(),
                'nextDueAmount' => $this->next_due_inst !== null ? (float) $this->next_due_inst : null,
                'lastDueDate' => $this->last_due_inst_date?->toDateString(),
                'typeOfPaid' => $this->type_of_paid ?? '',
                'typeOfPaidNote' => $this->type_of_paid_note ?? '',
                'financeCompany' => $this->finance_company ?? '',
                'frontEndFee' => $this->front_end_fee !== null ? (float) $this->front_end_fee : null,
                'discountAmount' => $this->discount_amount !== null ? (float) $this->discount_amount : null,
                'creditCardFee' => $this->credit_card_fee !== null ? (float) $this->credit_card_fee : null,
                'subsidyFromAgent' => $this->subsidise_from_agent !== null ? (float) $this->subsidise_from_agent : null,
                'subsidyToFinance' => $this->subsidise_to_finance !== null ? (float) $this->subsidise_to_finance : null,
            ],
            // Withholding-tax block.
            'wht' => [
                'status' => $this->wht_status ?? '',
                'amount' => $this->wht_amt !== null ? (float) $this->wht_amt : null,
            ],
            // Cancellation / refund block (populated from insurehub_legacy.refunds).
            'cancellation' => $this->cancel_status !== null ? [
                'status' => $this->cancel_status ?? '',
                'refundPremium' => $this->refund_premium !== null ? (float) $this->refund_premium : null,
                'refundVat' => $this->refund_vat !== null ? (float) $this->refund_vat : null,
                'refundTotalPremium' => $this->refund_total_premium !== null ? (float) $this->refund_total_premium : null,
                'refundDiscount' => $this->refund_discount !== null ? (float) $this->refund_discount : null,
                'netRefundAmount' => $this->net_refund_amount !== null ? (float) $this->net_refund_amount : null,
                'refundRebateAmt' => $this->refund_rebate_amt !== null ? (float) $this->refund_rebate_amt : null,
                'refundRebateOv' => $this->refund_rebate_ov !== null ? (float) $this->refund_rebate_ov : null,
            ] : null,
            'cancellationReview' => $this->status === 'cancelled' ? [
                'reviewedAt' => $this->cancellation_reviewed_at?->toIso8601String(),
                'reviewedByUserId' => $this->cancellation_reviewed_by_user_id !== null ? (string) $this->cancellation_reviewed_by_user_id : null,
                'refundAmount' => $this->refund_amount !== null ? (float) $this->refund_amount : null,
                'clawbackAmount' => $this->commission_clawback_amount !== null ? (float) $this->commission_clawback_amount : null,
                'checks' => [
                    'refund' => $this->cancel_check_refund ?? 'pending',
                    'clawback' => $this->cancel_check_clawback ?? 'pending',
                    'carrierDeduct' => $this->cancel_check_carrier_deduct ?? 'pending',
                ],
                'note' => $this->cancel_review_note,
            ] : null,
            // Mailing block.
            'mailing' => [
                'address' => $this->mailing_add_by_policy ?? '',
                'date' => $this->mailing_date?->toDateString(),
                'note' => $this->mailing_note ?? '',
            ],
            // Data-quality flags applied by the importer.
            'dataQuality' => [
                'vehicleOnNonMotor' => (bool) $this->vehicle_on_non_motor,
                'premiumCheck' => $this->premium_check ?? '',
                'importNotes' => $this->import_notes ?? '',
            ],
            'riders' => $this->whenLoaded(
                'riders',
                fn () => $this->riders->map(fn ($r) => [
                    'id' => (string) $r->id,
                    'slot' => $r->slot !== null ? (int) $r->slot : null,
                    'productId' => $r->product_id !== null ? (string) $r->product_id : null,
                    'name' => $r->name,
                    'premium' => (float) $r->premium,
                    'commission' => [
                        'rateInh' => $r->com_rate_inh !== null ? (float) $r->com_rate_inh : null,
                        'amtInh' => $r->com_amt_inh !== null ? (float) $r->com_amt_inh : null,
                        'rateAg' => $r->com_rate_ag !== null ? (float) $r->com_rate_ag : null,
                        'amtAg' => $r->com_amt_ag !== null ? (float) $r->com_amt_ag : null,
                    ],
                    'notes' => $r->notes ?? '',
                ]),
                fn () => [],
            ),
            'beneficiaries' => $this->whenLoaded(
                'beneficiaries',
                fn () => $this->beneficiaries->map(fn ($b) => [
                    'id' => (string) $b->id,
                    'name' => $b->name,
                    'relation' => $b->relation ?? '',
                    'share' => (float) $b->share,
                ]),
                fn () => [],
            ),
            // Phase C-4 canonical risk block. Emits `{ kind, fields }` where
            // fields are read via PolicyRiskShim (prefers policies.risk_data,
            // falls back to legacy columns during the shim window, logs
            // fallbacks on the `risk_shim` channel so ops can prove
            // risk_data is authoritative before the drop migration).
            //
            // Legacy `motor` / `property` / flat travel-life-health emission
            // below is KEPT until C-19 (post drop-column migration) so
            // existing frontend consumers keep working during the shim.
            'risk' => $this->buildRiskBlock(),
            'motor' => $this->motor_vehicle_brand !== null ? [
                'vehicleBrand' => $this->motor_vehicle_brand ?? '',
                'vehicleModel' => $this->motor_vehicle_model ?? '',
                'licenseNo' => $this->motor_license_no ?? '',
                'engineNo' => $this->motor_engine_no ?? '',
                'chassisNo' => $this->motor_chassis_no ?? '',
                'registerYear' => $this->motor_register_year ?? '',
                'noPassenger' => (int) ($this->motor_no_passenger ?? 0),
                'typeDriver' => $this->motor_type_driver ?? '',
                'typeVehicle' => $this->motor_type_vehicle ?? '',
                'notes' => $this->motor_notes ?? '',
            ] : null,
            'property' => $this->property_insured_name !== null ? [
                'insuredName' => $this->property_insured_name ?? '',
                'insuredAddress' => $this->property_insured_address ?? '',
                'buildingCoverage' => (float) ($this->property_building_cov ?? 0),
                'furnitureCoverage' => (float) ($this->property_furniture_cov ?? 0),
                'stockCoverage' => (float) ($this->property_stock_cov ?? 0),
                'otherCoverage' => (float) ($this->property_other_cov ?? 0),
                'otherDetail' => $this->property_other_detail ?? '',
                'notes' => $this->property_notes ?? '',
            ] : null,
            // Phase B-2 — travel / life / health context. Emitted flat so
            // the wizard/edit views can bind directly without checking a
            // sub-object shape. Null-safe casts keep motor rows clean.
            'tripDestination' => $this->trip_destination,
            'tripStart' => $this->trip_start,
            'tripEnd' => $this->trip_end,
            'travelerCount' => $this->traveler_count !== null ? (int) $this->traveler_count : null,
            'travelerPassport' => $this->traveler_passport,
            'insuredPersonName' => $this->insured_person_name,
            'insuredPersonIdCard' => $this->insured_person_id_card,
            'insuredPersonBirthDate' => $this->insured_person_birth_date,
            'sumAssured' => $this->sum_assured !== null ? (float) $this->sum_assured : null,
            'premiumPayingTerm' => $this->premium_paying_term !== null ? (int) $this->premium_paying_term : null,
            // #16 — ระยะชำระเบี้ย / ระยะคุ้มครอง (15/90)
            'coverageToAge' => $this->coverage_to_age !== null ? (int) $this->coverage_to_age : null,
            // ฐานการคำนวณระยะคุ้มครอง: age|years|renewable (+ ปีสำหรับแผน years)
            'coverageBasis' => $this->coverage_basis,
            'coverageYears' => $this->coverage_years !== null ? (int) $this->coverage_years : null,
            'effectivePremiumTerm' => $this->effective_premium_term,
            'effectiveCoverageToAge' => $this->effective_coverage_to_age,
            'effectiveCoverageBasis' => $this->effective_coverage_basis,
            'effectiveCoverageYears' => $this->effective_coverage_years,
            'coverageEndDate' => $this->coverage_end_date?->toDateString(),
            'premiumStillDueByTerm' => $this->premium_still_due_by_term,
            'termLabel' => $this->term_label,
            // ทวงเบี้ยรายปี — วันนัดชำระถัดไป / ปีที่เท่าไหร่ / จ่ายครบหรือยัง
            'premiumAnniversary' => \App\Services\Policy\PremiumAnniversary::forPolicy($this->resource),
            'healthDeclaration' => $this->health_declaration,
            'healthBeneficiaryName' => $this->health_beneficiary_name,
            'healthBeneficiaryRelation' => $this->health_beneficiary_relation,
            'events' => PolicyEventResource::collection($this->whenLoaded('events')),
            'payments' => PolicyPaymentResource::collection($this->whenLoaded(
                'payments',
                fn () => $this->payments->each(fn ($p) => $p->setRelation('policy', $this->resource)),
            )),
            'documents' => PolicyDocumentResource::collection($this->whenLoaded('documents')),
            'rebate' => $this->whenLoaded(
                'rebate',
                fn () => PolicyRebateResource::collection($this->rebate)->resolve()[0] ?? null,
                fn () => null,
            ),
        ];
    }

    /**
     * Canonical risk block emission — reads via PolicyRiskShim so
     * risk_data has priority over legacy columns. `kind` is resolved
     * from the loaded product.productType (populated in C-3) with a
     * runtime derivation fallback for tenants whose product_types.kind
     * hasn't been seeded.
     *
     * @return array{kind: string|null, fields: array<string, mixed>}|null
     */
    /**
     * The customer's earliest policy effective_date (across all their
     * policies, this one included), as an ISO date string or null.
     * Powers the "years with InsureHub" tenure metric.
     */
    private function customerFirstPolicyDate(): ?string
    {
        if ($this->customer_id === null) {
            return null;
        }
        $min = Policy::query()
            ->where('tenant_id', $this->tenant_id)
            ->where('customer_id', $this->customer_id)
            ->whereNull('deleted_at')
            ->whereNotNull('effective_date')
            ->min('effective_date');

        return $min ? Carbon::parse($min)->toDateString() : null;
    }

    /**
     * Sum of additional (pro-rata) premium recorded across this policy's
     * premium-change endorsements (สลักหลังเบี้ยเพิ่ม). 0 when there are none.
     */
    private function endorsementPremiumTotal(): float
    {
        $sum = 0.0;
        $events = PolicyEvent::query()
            ->where('policy_id', $this->id)
            ->whereIn('type', ['endorsement.premium_change', 'endorsement.premium_coverage_change'])
            ->whereNull('voided_at')
            ->get(['payload']);
        foreach ($events as $e) {
            $sum += (float) ($e->payload['additionalTotal'] ?? 0);
        }

        return round($sum, 2);
    }

    private function renewedFrom(): ?array
    {
        if ($this->ref_app_to_id === null) {
            return null;
        }
        $source = Policy::withTrashed()->where('tenant_id', $this->tenant_id)->find($this->ref_app_to_id);

        return $source === null ? null : RenewalService::summary($source) + [
            'customerYear' => $source->customer_year !== null ? (int) $source->customer_year : null,
            'periodLabel' => PolicyPeriodLabel::forPolicy($source),
        ];
    }

    private function renewedTo(): ?array
    {
        if (! $this->resource->exists) {
            return null;
        }
        $count = $this->resource->renewals()->count();
        if ($count === 0) {
            return null;
        }
        $live = RenewalService::liveRenewalOf($this->resource);
        $shown = $live ?? $this->resource->renewals()->first();

        return RenewalService::summary($shown) + ['live' => $live !== null, 'count' => $count];
    }

    private function buildRiskBlock(): ?array
    {
        $kind = $this->resolveRiskKind();
        if ($kind === null) {
            return null;
        }
        $fields = PolicyRiskShim::readerAll($this->resource, $kind);
        // Motor's three top-level-only fields aren't in the shim map (they
        // stay top-level forever per B2 §3) — surface them here so the
        // canonical block is complete.
        if ($kind === 'motor') {
            foreach (['license_no' => 'motor_license_no', 'vehicle_brand' => 'motor_vehicle_brand', 'vehicle_model' => 'motor_vehicle_model'] as $key => $col) {
                if ($this->{$col} !== null) {
                    $fields[$key] = $this->{$col};
                }
            }
        }

        // `riders.rows` is edited independently of the risk schema (the wizard's
        // สัญญาเพิ่มเติม table), so it isn't in the shim's per-kind key map. Surface
        // it directly from risk_data so the canonical block carries the riders —
        // otherwise a life policy's riders don't reach the page and it shows
        // "ยังไม่มีสัญญาเพิ่มเติม" despite having them.
        $risk = is_array($this->risk_data) ? $this->risk_data
            : (is_string($this->risk_data) ? (json_decode($this->risk_data, true) ?: []) : []);
        if (isset($risk['riders.rows']) && is_array($risk['riders.rows'])) {
            $fields['riders.rows'] = $risk['riders.rows'];
        }

        return ['kind' => $kind, 'fields' => $fields];
    }

    private function resolveRiskKind(): ?string
    {
        // Prefer the stored kind on product_types (C-3 backfill). Both the
        // stored kind and the runtime derivation pass through
        // PolicyRiskShim::canonicalKind so `property` (derive) normalizes
        // to `fire` (shim vocabulary).
        $stored = $this->product?->productType?->kind;
        if ($stored !== null) {
            return PolicyRiskShim::canonicalKind($stored);
        }
        $product = $this->product;
        if ($product !== null) {
            $derived = ProductKind::derive(
                $product->type ?? '',
                $product->category ?? '',
                $product->sub_category_2 ?? '',
                $product->sub_category ?? '',
            );

            return $derived !== null ? PolicyRiskShim::canonicalKind($derived) : null;
        }

        return null;
    }

    /**
     * C-20: surface the frozen hub->agent / carrier->hub flat rates for the
     * wizard's premium+payment section. Reads the policy's commission_snapshot
     * via the same reader the resolvers use. Returns frozen=false with null
     * rates when the policy predates snapshotting (resolves live).
     *
     * @return array<string,mixed>
     */
    private function verificationPayload(): array
    {
        $open = PolicyVerification::open($this->resource);
        $rejected = $open === null ? PolicyVerification::lastRejected($this->resource) : null;

        return [
            'pending' => $open !== null ? PolicyVerification::row($open) : null,
            'lastRejected' => $rejected !== null ? PolicyVerification::row($rejected) : null,
        ];
    }

    private function commissionSnapshotPayload(): array
    {
        $snap = CommissionSnapshot::fromPolicy($this->resource);
        if ($snap === null) {
            return ['frozen' => false, 'hubToAgentRate' => null, 'carrierToHubRate' => null, 'capturedAt' => null];
        }

        $hub = $snap->rateRow(ProductCommissionRate::DIRECTION_HUB_TO_AGENT);
        $carrier = $snap->rateRow(ProductCommissionRate::DIRECTION_CARRIER_TO_HUB);

        return [
            'frozen' => true,
            // Headline rate: flat rate for non-life, year-1 rate for life
            // (life_years vector). scheme lets the UI label it (e.g. "ปีที่ 1").
            'scheme' => $hub?->scheme ?? $carrier?->scheme,
            'hubToAgentRate' => $this->headlineRate($hub),
            'carrierToHubRate' => $this->headlineRate($carrier),
            'capturedAt' => $snap->capturedAt(),
        ];
    }

    /**
     * The single "headline" commission rate for a frozen rate row: the flat
     * rate under scheme=flat, or the year-1 rate under scheme=life_years. This
     * is what the wizard's premium section shows as the policy's commission.
     */
    private function headlineRate(?ProductCommissionRate $row): ?float
    {
        if ($row === null) {
            return null;
        }
        if ($row->scheme === ProductCommissionRate::SCHEME_LIFE_YEARS) {
            return $row->yr_1 !== null ? (float) $row->yr_1 : null;
        }

        return $row->flat_rate !== null ? (float) $row->flat_rate : null;
    }
}
