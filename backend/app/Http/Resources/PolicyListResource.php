<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lean list-row shape for /api/v1/policies index.
 * Wraps the raw DB row returned by PolicyController::index (with joined
 * customer/agent/carrier/product columns) so the frontend list table
 * doesn't need any extra fetches.
 *
 * The heavier full-detail shape (with rebate/riders/etc children) stays on
 * PolicyResource for /api/v1/policies/{id}.
 *
 * @mixin \stdClass
 */
class PolicyListResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'quoteNo' => $this->quote_no,
            'applicationNo' => $this->application_no,
            'policyNo' => $this->policy_no,
            'customerId' => (string) $this->customer_id,
            'productId' => (string) $this->product_id,
            'carrierId' => (string) $this->carrier_id,
            'writingAgentId' => (string) $this->writing_agent_id,
            'status' => $this->status,
            // Original Thai label from insurehub_legacy.lu_policy_status
            // (via policy_statuses.name_th). Preferred for display; `status`
            // is the frontend enum used for filtering/badge colors.
            'statusLabel' => $this->status_label ?? $this->status,
            'statusGroup' => $this->status_group,
            'newOrRenew' => $this->new_or_renew,
            'policyYear' => (int) ($this->policy_year ?? 1),
            'customerYear' => isset($this->customer_year) ? (int) $this->customer_year : null,
            'refAppToId' => isset($this->ref_app_to_id) ? (string) $this->ref_app_to_id : null,
            'periodLabel' => $this->period_label ?? null,
            // #16 — 15/90 (term/coverage). Computed from raw columns (lean list, no model).
            'termLabel' => $this->termLabel(),
            'coverageEndDate' => $this->coverageEndDate(),
            'coverage' => (float) $this->coverage,
            'annualPremium' => (float) $this->annual_premium,
            'premiumMode' => $this->premium_mode,
            'appDate' => $this->app_date,
            // วันที่สมัคร = create_date (Access Create_date); วันที่อนุมัติ = approved_date.
            'createDate' => $this->create_date,
            'approvedDate' => $this->approved_date,
            'effectiveDate' => $this->effective_date,
            'expiryDate' => $this->expiry_date,
            'issueDate' => $this->issue_date,
            'cancelDate' => $this->cancel_date,
            'freelookActive' => (bool) $this->freelook_active,
            'premiumCheck' => $this->premium_check ?? '',
            // Joined display columns — saves the client from N+1 lookups.
            'customerCode' => $this->customer_code,
            // Corporate customers carry their name in juristic_name (incl. the
            // บริษัท/ห้างหุ้นส่วน prefix); people use first+last. Mirror the
            // frontend customerDisplayName() helper so names match everywhere.
            'customerName' => $this->customer_type === 'corporate'
                ? trim((string) ($this->customer_juristic_name ?? ''))
                : trim(($this->customer_first_name ?? '') . ' ' . ($this->customer_last_name ?? '')),
            'agentCode' => $this->agent_code,
            'agentName' => trim(($this->agent_first_name ?? '') . ' ' . ($this->agent_last_name ?? '')),
            'carrierCode' => $this->carrier_code,
            'carrierName' => $this->carrier_name,
            'productCode' => $this->product_code,
            'productName' => $this->product_name,
            // Motor fields — non-motor policies leave these null. The UI
            // renders them in the "vehicle" column when present.
            'motorLicenseNo' => $this->motor_license_no,
            'motorVehicleBrand' => $this->motor_vehicle_brand,
            'motorVehicleModel' => $this->motor_vehicle_model,
        ];
    }

    /** Effective premium term / coverage-to-age as "15/90"; null if neither known. */
    private function termLabel(): ?string
    {
        $term = $this->premium_paying_term ?: ($this->product_pay_years ?: null);
        $age = $this->coverage_to_age ?: ($this->product_coverage_to_age ?: null);
        if ($term === null && $age === null) {
            return null;
        }
        return ($term ?? '–') . '/' . ($age ?? '–');
    }

    /** Coverage-end date = insured birthdate + effective coverage-to-age; null if unknown. */
    private function coverageEndDate(): ?string
    {
        $age = $this->coverage_to_age ?: ($this->product_coverage_to_age ?: null);
        $birth = $this->insured_person_birth_date;
        if ($age === null || $birth === null) {
            return null;
        }
        try {
            return \Illuminate\Support\Carbon::parse($birth)->addYears((int) $age)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }
}
