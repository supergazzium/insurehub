<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AdminAgentApprovalController;
use App\Http\Controllers\Api\AdminRoleController;
use App\Http\Controllers\Api\AdminUserController;
use App\Http\Controllers\Api\AgentCommissionController;
use App\Http\Controllers\Api\AgentController;
use App\Http\Controllers\Api\AgentDocumentController;
use App\Http\Controllers\Api\AgentFollowUpController;
use App\Http\Controllers\Api\AgentNoteController;
use App\Http\Controllers\Api\CollectionsController;
use App\Http\Controllers\Api\FollowUpController;
use App\Http\Controllers\Api\PolicyFollowUpActionController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\AgentHierarchyController;
use App\Http\Controllers\Api\RankPromotionController;
use App\Http\Controllers\Api\RankController;
use App\Http\Controllers\Api\LevelProgressController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CarrierBankAccountController;
use App\Http\Controllers\Api\CarrierContactController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\CarrierContactGroupController;
use App\Http\Controllers\Api\CarrierController;
use App\Http\Controllers\Api\CarrierCredentialController;
use App\Http\Controllers\Api\CarrierProductTypeRateController;
use App\Http\Controllers\Api\CommissionPayoutController;
use App\Http\Controllers\Api\CommissionReceiptController;
use App\Http\Controllers\Api\CommissionTierController;
use App\Http\Controllers\Api\ContractController;
use App\Http\Controllers\Api\CustomerAssignmentController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\CustomerKycDocController;
use App\Http\Controllers\Api\CustomerReferralLinkController;
use App\Http\Controllers\Api\EmailOtpController;
use App\Http\Controllers\Api\EmailTemplateController;
use App\Http\Controllers\Api\EndorsementController;
use App\Http\Controllers\Api\ImportFailureController;
use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\MeAgentController;
use App\Http\Controllers\Api\MeCampaignController;
use App\Http\Controllers\Api\MeSupportCaseController;
use App\Http\Controllers\Api\MotorActTariffController;
use App\Http\Controllers\Api\PolicyController;
use App\Http\Controllers\Api\PolicyDocumentController;
use App\Http\Controllers\Api\PolicyEventController;
use App\Http\Controllers\Api\PolicyPaymentController;
use App\Http\Controllers\Api\PolicyRebateController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductTaxonomyController;
use App\Http\Controllers\Api\ProductTypeController;
use App\Http\Controllers\Api\PublicController;
use App\Http\Controllers\Api\QuoteController;
use App\Http\Controllers\Api\RecruitmentLinkController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RenewalFollowUpController;
use App\Http\Controllers\Api\RenewalNoticeController;
use App\Http\Controllers\Api\SupportCaseController;
use App\Http\Controllers\Api\TenantController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API routes — mounted at /api/v1 (see bootstrap/app.php).
|--------------------------------------------------------------------------
*/

Route::post('auth/login', [AuthController::class, 'login']);
Route::post('auth/email-otp/send', [EmailOtpController::class, 'send']);
Route::post('auth/email-otp/verify', [EmailOtpController::class, 'verify']);
Route::post('auth/check-availability', [AuthController::class, 'checkAvailability']);
Route::post('auth/register', [AuthController::class, 'register']);
Route::post('auth/forgot-password', [AuthController::class, 'forgotPassword']);
Route::post('auth/reset-password', [AuthController::class, 'resetPassword']);

// #1 — LINE Login. The authorize-URL for the LOGIN flow + the callback are
// public (LINE redirects the browser to the callback with no auth header).
// The CONNECT flow's authorize-URL needs the signed-in user — see below.
Route::get('auth/line/login-url', [AuthController::class, 'lineRedirect']);
Route::get('auth/line/callback', [AuthController::class, 'lineCallback']);

// Unauthenticated public data (recruitment-link preview, lookups, etc.)
Route::get('public/recruit/{token}', [PublicController::class, 'recruitLink']);
Route::get('public/lookup/banks', [PublicController::class, 'banks']);
Route::get('public/lookup/provinces', [PublicController::class, 'provinces']);
Route::get('public/lookup/districts', [PublicController::class, 'districts']);
Route::get('public/lookup/sub-districts', [PublicController::class, 'subDistricts']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function (): void {
    Route::post('auth/logout', [AuthController::class, 'logout']);
    Route::get('auth/me', [AuthController::class, 'me']);
    Route::post('auth/change-password', [MeAgentController::class, 'changePassword']);
    Route::post('me/agent/change-email', [MeAgentController::class, 'changeEmail']);
    // #1 — LINE connect/disconnect (link the signed-in user's account).
    Route::get('auth/line/connect-url', [AuthController::class, 'lineRedirect']);
    Route::post('auth/line/disconnect', [AuthController::class, 'lineDisconnect']);

    // Agent portal — "me as an agent" endpoints. Every route checks
    // users.agent_id is set; admins-with-no-agent get 404.
    Route::get('me/agent', [MeAgentController::class, 'show']);
    // Agent-portal support cases. Scoped to the agent's OWN cases; agents hold
    // none of the staff support_cases.* permissions by design.
    // Agent-scoped customer picker for the portal case form (their book only).
    Route::get('me/customers', [MeSupportCaseController::class, 'customers']);
    Route::post('me/customers', [MeSupportCaseController::class, 'storeCustomer']);
    Route::get('me/support-cases', [MeSupportCaseController::class, 'index']);
    Route::post('me/support-cases', [MeSupportCaseController::class, 'store']);
    Route::get('me/support-cases/{supportCase}', [MeSupportCaseController::class, 'show']);
    Route::post('me/support-cases/{supportCase}/outcome', [MeSupportCaseController::class, 'reportOutcome']);
    Route::get('me/support-cases/{supportCase}/attachments', [MeSupportCaseController::class, 'attachments']);
    Route::post('me/support-cases/{supportCase}/documents', [MeSupportCaseController::class, 'uploadDocument']);
    Route::get('me/support-cases/{supportCase}/attachments/{attachment}', [MeSupportCaseController::class, 'downloadAttachment']);
    // Agent-portal campaigns. Agents hold NONE of the staff campaigns.*
    // permissions by design; visibility is ownership-based (audience
    // membership + an agent-visible status), enforced in the controller.
    Route::get('me/campaigns', [MeCampaignController::class, 'index']);
    Route::get('me/campaigns/{campaign}', [MeCampaignController::class, 'show']);
    Route::post('me/campaigns/{campaign}/join', [MeCampaignController::class, 'join']);
    Route::post('me/campaigns/{campaign}/redeem', [MeCampaignController::class, 'redeem']);
    Route::patch('me/agent/profile', [MeAgentController::class, 'updateProfile']);
    Route::patch('me/agent/id-document', [MeAgentController::class, 'updateIdDocument']);
    Route::patch('me/agent/license', [MeAgentController::class, 'updateLicense']);
    Route::patch('me/agent/bank', [MeAgentController::class, 'updateBank']);
    Route::patch('me/agent/address', [MeAgentController::class, 'updateAddress']);
    Route::patch('me/agent/delivery', [MeAgentController::class, 'updateDelivery']);
    Route::patch('me/agent', [MeAgentController::class, 'updateAll']);
    Route::post('me/agent/profile-photo', [MeAgentController::class, 'uploadProfilePhoto']);
    Route::post('me/agent/id-photo', [MeAgentController::class, 'uploadIdPhoto']);
    Route::post('me/agent/bank-book-photo', [MeAgentController::class, 'uploadBankBookPhoto']);
    // Streamed download of the current agent's own photos (profile/id/bank).
    // Files live on the private `local` disk — this route serves them
    // after session auth so <img> can render sensitive images without
    // exposing a public /storage URL.
    Route::get('me/agent/photo/{kind}', [MeAgentController::class, 'photo']);
    Route::get('me/agent/id-card-unmask', [MeAgentController::class, 'unmaskIdCard']);
    Route::get('me/agent/referral-link', [MeAgentController::class, 'referralLink']);
    Route::get('me/agent/downline', [MeAgentController::class, 'downline']);
    Route::get('me/agent/relations', [MeAgentController::class, 'relations']);
    Route::get('me/agent/earnings', [MeAgentController::class, 'earnings']);
    Route::get('me/agent/commission-detail', [MeAgentController::class, 'commissionDetail']);
    // Read-only, agent-scoped follow-up (งานค้าง) tracker — own policies only.
    Route::get('me/agent/follow-ups', [AgentFollowUpController::class, 'index']);
    // Read-only policy detail — own policies only (404 for others).
    Route::get('me/agent/policies', [MeAgentController::class, 'policies']);
    Route::get('me/agent/policies/{policy}', [MeAgentController::class, 'showPolicy']);
    Route::get('me/agent/payouts/{batch}/statement/direct', [MeAgentController::class, 'payoutStatementDirect']);
    Route::get('me/agent/payouts/{batch}/statement/referral', [MeAgentController::class, 'payoutStatementReferral']);
    Route::get('me/agent/payouts/{batch}/statement', [MeAgentController::class, 'payoutStatement']);
    Route::get('me/agent/payouts/{batch}/certificate', [MeAgentController::class, 'payoutCertificate']);

    // RBAC admin — roles, permissions catalog, user role assignment.
    Route::get('admin/roles', [AdminRoleController::class, 'index']);
    Route::post('admin/roles', [AdminRoleController::class, 'store']);
    Route::get('admin/roles/{role}', [AdminRoleController::class, 'show']);
    Route::patch('admin/roles/{role}', [AdminRoleController::class, 'update']);
    Route::put('admin/roles/{role}/permissions', [AdminRoleController::class, 'setPermissions']);
    Route::delete('admin/roles/{role}', [AdminRoleController::class, 'destroy']);
    Route::get('admin/permissions', [AdminRoleController::class, 'permissions']);
    Route::get('admin/users', [AdminUserController::class, 'index']);
    Route::post('admin/users', [AdminUserController::class, 'store']);
    Route::get('admin/users/{user}', [AdminUserController::class, 'show']);
    Route::patch('admin/users/{user}/role', [AdminUserController::class, 'setRole']);
    Route::post('admin/users/{user}/overrides', [AdminUserController::class, 'addOverride']);
    Route::delete('admin/users/{user}/overrides/{overrideId}', [AdminUserController::class, 'removeOverride']);

    // Admin approval + oversight (role-gated inside the controller).
    Route::get('admin/agents/pending', [AdminAgentApprovalController::class, 'pending']);
    Route::post('admin/agents/{agent}/approve', [AdminAgentApprovalController::class, 'approve']);
    Route::post('admin/agents/{agent}/reject', [AdminAgentApprovalController::class, 'reject']);
    Route::get('admin/agents/{agent}/audit', [AdminAgentApprovalController::class, 'audit']);
    Route::get('admin/agents/{agent}/downline-tree', [AdminAgentApprovalController::class, 'downlineTree']);

    // Phase 7b — Admin payout cycle.
    // Admin payout routes removed with the old commission engine. The new
    // MGM commission_ledgers + payout system will re-introduce equivalents.

    // MGM commission tiers — 3 admin-editable tiers (TIER_FULL / TIER_PARTIAL /
    // TIER_DIRECT_ONLY). Renames + per-cell rate edits only; number of tiers is
    // fixed. See CommissionTierController.
    // Per-agent commission detail (ledger rows + upline chain + totals).
    Route::get('agents/{agentCode}/commission-detail', [AgentCommissionController::class, 'show']);
    Route::get('agents/{agentCode}/payout-batches', [AgentCommissionController::class, 'payoutBatches']);

    Route::get('commission-tiers', [CommissionTierController::class, 'index']);
    Route::patch('commission-tiers/{commissionTier}', [CommissionTierController::class, 'update']);
    Route::patch('commission-tiers/{commissionTier}/rates/{rate}', [CommissionTierController::class, 'updateRate']);

    // Agent commission payout batches — ทำจ่ายค่าคอมประจำเดือน (ตัวแทน).
    Route::post('commission-payout-batches/preview', [CommissionPayoutController::class, 'preview']);
    // Agent-first payout endpoints — MUST be registered before the {batch}
    // routes so "by-agent" is not captured as a batch id.
    Route::get('commission-payout-batches/by-agent', [CommissionPayoutController::class, 'byAgent']);
    Route::get('commission-payout-batches/by-agent/{agent}', [CommissionPayoutController::class, 'agentDetail'])->whereNumber('agent');
    // History / management reads — MUST precede the {batch} routes so these
    // static paths are not captured as a batch id.
    Route::get('commission-payout-batches/history', [CommissionPayoutController::class, 'history']);
    Route::get('commission-payout-batches/summary', [CommissionPayoutController::class, 'summary']);
    Route::get('commission-payout-batches/find-by-reference', [CommissionPayoutController::class, 'findByReference']);
    Route::get('commission-payout-batches/wht-report', [CommissionPayoutController::class, 'whtReport']);
    Route::get('commission-payout-batches', [CommissionPayoutController::class, 'index']);
    Route::post('commission-payout-batches', [CommissionPayoutController::class, 'store']);
    Route::get('commission-payout-batches/{batch}', [CommissionPayoutController::class, 'show']);
    Route::patch('commission-payout-batches/{batch}', [CommissionPayoutController::class, 'rename']);
    Route::get('commission-payout-batches/{batch}/audit-log', [CommissionPayoutController::class, 'auditLog']);
    Route::post('commission-payout-batches/{batch}/adjustments', [CommissionPayoutController::class, 'addAdjustment']);
    Route::post('commission-payout-batches/{batch}/mark-paid', [CommissionPayoutController::class, 'markPaid']);
    Route::post('commission-payout-batches/{batch}/approve', [CommissionPayoutController::class, 'approve']);
    Route::post('commission-payout-batches/{batch}/unapprove', [CommissionPayoutController::class, 'unapprove']);
    Route::post('commission-payout-batches/{batch}/generate-pdfs', [CommissionPayoutController::class, 'generatePdfs']);
    Route::get('commission-payout-batches/{batch}/agents/{code}/pdf/direct', [CommissionPayoutController::class, 'agentPdfDirect']);
    Route::get('commission-payout-batches/{batch}/agents/{code}/pdf/referral', [CommissionPayoutController::class, 'agentPdfReferral']);
    Route::get('commission-payout-batches/{batch}/agents/{code}/pdf', [CommissionPayoutController::class, 'agentPdf']);
    Route::get('commission-payout-batches/{batch}/export.csv', [CommissionPayoutController::class, 'exportCsv']);
    Route::get('commission-payout-batches/{batch}/bank.csv', [CommissionPayoutController::class, 'bankCsv']);
    Route::get('commission-payout-batches/{batch}/payees/{payee}/certificate', [CommissionPayoutController::class, 'certificate']);
    Route::post('commission-payout-batches/{batch}/cancel', [CommissionPayoutController::class, 'cancel']);
    // Per-agent bulk-run pay (each agent = separate transfer with its own ref).
    Route::post('commission-payout-batches/{batch}/agents/{agent}/mark-paid', [CommissionPayoutController::class, 'markAgentPaid']);
    // Wrong-payment handling — reverse (void) whole batch or one agent, then re-issue.
    Route::post('commission-payout-batches/{batch}/reverse', [CommissionPayoutController::class, 'reverse']);
    Route::post('commission-payout-batches/{batch}/agents/{agent}/reverse', [CommissionPayoutController::class, 'reverseAgent']);
    Route::post('commission-payout-batches/{batch}/reissue', [CommissionPayoutController::class, 'reissue']);
    // Per-item exclude / re-include before pay.
    Route::post('commission-payout-batches/{batch}/items/{item}/exclude', fn (\Illuminate\Http\Request $r, \App\Models\CommissionPayoutBatch $batch, int $item) => app(CommissionPayoutController::class)->setItemExcluded($r, $batch, $item, true));
    Route::post('commission-payout-batches/{batch}/items/{item}/include', fn (\Illuminate\Http\Request $r, \App\Models\CommissionPayoutBatch $batch, int $item) => app(CommissionPayoutController::class)->setItemExcluded($r, $batch, $item, false));
    Route::post('commission-payout-batches/{batch}/agents/{agentId}/exclude', fn (\Illuminate\Http\Request $r, \App\Models\CommissionPayoutBatch $batch, int $agentId) => app(CommissionPayoutController::class)->setAgentExcluded($r, $batch, $agentId, true));
    Route::post('commission-payout-batches/{batch}/agents/{agentId}/include', fn (\Illuminate\Http\Request $r, \App\Models\CommissionPayoutBatch $batch, int $agentId) => app(CommissionPayoutController::class)->setAgentExcluded($r, $batch, $agentId, false));

    // บัญชี — Withholding-tax (ภาษีหัก ณ ที่จ่าย) report for tax filing.
    Route::get('wht-report', [\App\Http\Controllers\Api\WhtReportController::class, 'index']);
    Route::get('wht-report/export.csv', [\App\Http\Controllers\Api\WhtReportController::class, 'exportCsv']);

    // รับค่าคอมจากบริษัทประกัน (insurer commission receipt — Phase 1 manual).
    Route::get('commission-receivables', [CommissionReceiptController::class, 'index']);
    Route::get('commission-receivables/export', [CommissionReceiptController::class, 'export']);
    Route::post('commission-receivables/bulk-review', [CommissionReceiptController::class, 'bulkReview']);
    Route::post('commission-receivables/bulk-receive', [CommissionReceiptController::class, 'bulkReceive']);
    Route::post('commission-receivables/statement-match', [CommissionReceiptController::class, 'statementMatch']);
    Route::post('commission-receivables/adjustments', [CommissionReceiptController::class, 'storeAdjustment']);
    Route::get('commission-receivables/adjustments/suggest', [CommissionReceiptController::class, 'suggestAdjustment']);
    Route::get('commission-receivables/{receivable}', [CommissionReceiptController::class, 'show']);
    Route::delete('commission-receivables/{receivable}', [CommissionReceiptController::class, 'destroyAdjustment']);
    Route::patch('commission-receivables/{receivable}/review', [CommissionReceiptController::class, 'review']);
    Route::post('commission-receivables/{receivable}/receive', [CommissionReceiptController::class, 'receive']);
    Route::post('commission-receivables/{receivable}/confirm-received', [CommissionReceiptController::class, 'receive']);
    Route::post('commission-receivables/{receivable}/mark-no-commission', [CommissionReceiptController::class, 'markNoCommission']);
    Route::post('commission-receivables/{receivable}/reopen', [CommissionReceiptController::class, 'reopen']);
    Route::post('commission-receivables/{receivable}/resync-expected', [CommissionReceiptController::class, 'resyncExpected']);
    Route::get('commission-receivables/{receivable}/audit-log', [CommissionReceiptController::class, 'auditLog']);
    Route::get('commission-reconciliation/summary', [CommissionReceiptController::class, 'summary']);
    Route::get('commission-reconciliation/dashboard', [CommissionReceiptController::class, 'dashboard']);
    Route::get('commission-receipt-batches', [CommissionReceiptController::class, 'indexBatches']);
    Route::post('commission-receipt-batches', [CommissionReceiptController::class, 'storeBatch']);
    Route::get('commission-receipt-batches/{batch}', [CommissionReceiptController::class, 'showBatch']);
    Route::post('commission-receipt-batches/{batch}/files', [CommissionReceiptController::class, 'uploadFile']);
    Route::get('commission-receipt-files/{file}/download', [CommissionReceiptController::class, 'downloadFile']);

    // MGM product-types — full CRUD (unlike tiers which are fixed at 3).
    Route::apiResource('product-types', ProductTypeController::class)->except(['show']);

    // MGM (carrier × product-type) standard commission matrix. GET returns
    // the full grid pre-shaped for the admin UI; POST creates a new cell;
    // PATCH edits standard_rate on an existing cell; DELETE marks a
    // (carrier, type) as "not sold" (same effect as null standard_rate).
    Route::get('carrier-product-type-rates', [CarrierProductTypeRateController::class, 'index']);
    Route::post('carrier-product-type-rates', [CarrierProductTypeRateController::class, 'store']);
    Route::patch('carrier-product-type-rates/{rate}', [CarrierProductTypeRateController::class, 'update']);
    Route::delete('carrier-product-type-rates/{rate}', [CarrierProductTypeRateController::class, 'destroy']);

    // Tenant settings (single resource).
    Route::get('tenant', [TenantController::class, 'show']);
    Route::patch('tenant', [TenantController::class, 'update']);

    // Business entities — REST resource routes.
    Route::get('agents/hierarchy-rollup', [AgentHierarchyController::class, 'rollup']);
    Route::get('agents/level-progress-board', [LevelProgressController::class, 'board']);
    Route::apiResource('agents', AgentController::class);

    // การติดตามเงิน (payment collections / dunning)
    Route::get('collections', [CollectionsController::class, 'index']);
    Route::get('collections/{policy}', [CollectionsController::class, 'show']);
    Route::get('follow-ups', [FollowUpController::class, 'index']);
    Route::patch('policies/{policy}/freelook', [PolicyFollowUpActionController::class, 'freelook']);
    Route::get('policies/{policy}/cancellation-review', [PolicyFollowUpActionController::class, 'showCancellationReview']);
    Route::patch('policies/{policy}/cancellation-review', [PolicyFollowUpActionController::class, 'cancellationReview']);
    Route::post('policies/{policy}/payout-override', [PolicyFollowUpActionController::class, 'createPayoutOverride']);
    Route::delete('policies/{policy}/payout-override', [PolicyFollowUpActionController::class, 'revokePayoutOverride']);
    Route::get('verifications', [VerificationController::class, 'index']);
    Route::get('verifications/{verification}', [VerificationController::class, 'show']);
    Route::post('verifications/{verification}/approve', [VerificationController::class, 'approve']);
    Route::post('verifications/{verification}/reject', [VerificationController::class, 'reject']);
    Route::post('verifications/{verification}/cancel', [VerificationController::class, 'cancel']);
    Route::get('policies/{policy}/reminders', [CollectionsController::class, 'reminders']);
    Route::post('policies/{policy}/reminders', [CollectionsController::class, 'storeReminder']);

    // สายงาน (agent hierarchy) + level management + promotion approval queue
    Route::patch('agents/{agent}/hierarchy', [AgentHierarchyController::class, 'update']);
    Route::get('agents/{agent}/relations', [AgentHierarchyController::class, 'relations']);
    Route::post('agents/{agent}/documents/{kind}', [AgentDocumentController::class, 'upload']);
    Route::get('agents/{agent}/documents/{kind}', [AgentDocumentController::class, 'show']);
    Route::delete('agents/{agent}/documents/{kind}', [AgentDocumentController::class, 'destroy']);
    Route::get('agents/{agent}/notes', [AgentNoteController::class, 'index']);
    Route::post('agents/{agent}/notes', [AgentNoteController::class, 'store']);
    Route::get('agents/{agent}/level-progress', [LevelProgressController::class, 'show']);
    // Admin document photos: license (life/non-life), id-card, book-bank (#22, #24).
    Route::post('agents/{agent}/photo/{kind}', [AgentController::class, 'uploadPhoto']);
    Route::get('agents/{agent}/photo/{kind}', [AgentController::class, 'photo']);
    Route::get('ranks', [RankController::class, 'index']);
    Route::patch('ranks/{rank}', [RankController::class, 'update']);
    Route::post('agents/{agent}/rank-requests', [RankPromotionController::class, 'requestChange']);
    Route::get('rank-promotions', [RankPromotionController::class, 'index']);
    Route::post('rank-promotions/{rankPromotion}/approve', [RankPromotionController::class, 'approve']);
    Route::post('rank-promotions/{rankPromotion}/reject', [RankPromotionController::class, 'reject']);
    // Registered before apiResource so 'next-code' doesn't get parsed as
    // a customer id by the {customer} route parameter.
    Route::get('customers/next-code', [CustomerController::class, 'nextCode']);
    // C-12 prior-assets — feeds the wizard's "Reuse from prior policy"
    // dropdown. Registered before apiResource so /customers/{customer}
    // doesn't shadow /customers/{customer}/prior-assets (Laravel routes
    // sub-paths correctly either way, but keeping it grouped with the
    // apiResource makes intent clear).
    Route::get('customers/{customer}/prior-assets', [CustomerController::class, 'priorAssets']);
    Route::get('customers/{customer}/audit', [CustomerController::class, 'audit']);
    Route::apiResource('customers', CustomerController::class);
    Route::apiResource('carriers', CarrierController::class);
    Route::apiResource('carriers.bank-accounts', CarrierBankAccountController::class)
        ->parameters(['bank-accounts' => 'bankAccount'])
        ->only(['index', 'store', 'update', 'destroy']);
    Route::apiResource('carriers.contacts', CarrierContactController::class)
        ->only(['index', 'store', 'update', 'destroy']);
    Route::apiResource('carriers.credentials', CarrierCredentialController::class)
        ->parameters(['credentials' => 'credential'])
        ->only(['index', 'store', 'update', 'destroy']);
    // Tenant-wide label suggestions for the credential sticky-note picker.
    // Registered above the resource routes wouldn't be needed (no path
    // collision), but kept adjacent so the credentials surface is grouped.
    Route::get('carrier-credentials/labels', [CarrierCredentialController::class, 'labels']);
    Route::get('products/taxonomy-gaps', [ProductController::class, 'taxonomyGaps']);
    Route::apiResource('products', ProductController::class);
    Route::get('carriers/{carrier}/products/next-code', [ProductController::class, 'nextCode']);
    Route::get('product-categories', [ProductTaxonomyController::class, 'index']);

    // Phase 5 — Quotation module. Quotes live in the policies table with
    // status='quote'; converted quotes flip to 'application'.
    Route::get('quotes', [QuoteController::class, 'index']);
    Route::post('quotes', [QuoteController::class, 'store']);
    Route::get('quotes/act-tariffs', [QuoteController::class, 'actTariffs']);
    Route::post('quotes/premium/preview', [QuoteController::class, 'premiumPreview']);
    Route::get('quotes/{policy}', [QuoteController::class, 'show']);
    Route::patch('quotes/{policy}', [QuoteController::class, 'update']);
    Route::post('quotes/{policy}/convert', [QuoteController::class, 'convert']);
    Route::apiResource('contracts', ContractController::class);
    // C-11 draft endpoints — registered BEFORE apiResource so the
    // `/policies/draft` path isn't shadowed by `/policies/{policy}`. The
    // wizard auto-save (C-14) hits storeDraft on first blur; the promote
    // endpoints back the wizard's Save-Quotation and Submit buttons.
    Route::post('policies/draft', [PolicyController::class, 'storeDraft']);
    Route::patch('policies/{policy}/draft', [PolicyController::class, 'updateDraft']);
    Route::post('policies/{policy}/promote-to-quotation', [PolicyController::class, 'promoteToQuotation']);
    Route::post('policies/{policy}/promote-to-submitted', [PolicyController::class, 'promoteToSubmitted']);
    Route::get('policies/{policy}/renewal-draft', [PolicyController::class, 'renewalDraft']);
    Route::apiResource('policies', PolicyController::class);
    // Phase 6 — sectioned edit (parties/dates/premium/payment/notes/identifiers).
    Route::patch('policies/{policy}/section/{section}', [PolicyController::class, 'patchSection']);
    // Phase 8b — renewal actions (log touchpoints + email notice).
    Route::post('policies/{policy}/renewal/contacted', [PolicyController::class, 'markRenewalContacted']);
    Route::post('policies/{policy}/renewal/started', [PolicyController::class, 'markRenewalStarted']);
    Route::post('policies/{policy}/renewal/send-notice', [PolicyController::class, 'sendRenewalNotice']);
    // Renewal quotation pipeline — Phase B: request a next-term quote.
    Route::post('policies/{policy}/renewal/request-quote', [PolicyController::class, 'requestRenewalQuote']);
    // Renewal quotation pipeline — Phase E: send generated quote to customer + decline.
    Route::post('policies/{policy}/renewal/send-quote', [PolicyController::class, 'sendRenewalQuote']);
    Route::post('policies/{policy}/renewal/decline', [PolicyController::class, 'declineRenewal']);
    // Manual stage marker — log a stage without performing its real side-effect.
    Route::post('policies/{policy}/renewal/mark-stage', [PolicyController::class, 'markRenewalStage']);
    Route::post('policies/{policy}/renewal/reopen', [RenewalFollowUpController::class, 'reopen']);
    Route::get('policies/{policy}/renewal-followups', [RenewalFollowUpController::class, 'index']);
    Route::post('policies/{policy}/renewal-followups', [RenewalFollowUpController::class, 'store']);
    Route::get('policies/{policy}/renewal-notices', [RenewalNoticeController::class, 'index']);
    Route::post('policies/{policy}/renewal-notices', [RenewalNoticeController::class, 'store']);
    // Phase 9 — endorsements (event log per policy).
    Route::get('policies/{policy}/endorsements', [EndorsementController::class, 'index']);
    Route::post('policies/{policy}/endorsements', [EndorsementController::class, 'store']);
    // สลักหลังเบี้ยเพิ่ม (v1) — mutates the policy premium + records the delta.
    Route::post('policies/{policy}/endorsements/premium', [EndorsementController::class, 'storePremiumChange']);
    Route::patch('policies/{policy}/endorsements/premium/{event}', [EndorsementController::class, 'updatePremiumChange']);
    Route::post('policies/{policy}/endorsements/coverage', [EndorsementController::class, 'storeCoverageChange']);
    Route::patch('policies/{policy}/endorsements/coverage/{event}', [EndorsementController::class, 'updateCoverageChange']);
    // ปรับเบี้ย + ความคุ้มครอง (merged) — captures additional premium AND updates coverage.
    Route::post('policies/{policy}/endorsements/premium-coverage', [EndorsementController::class, 'storePremiumCoverageChange']);
    Route::patch('policies/{policy}/endorsements/premium-coverage/{event}', [EndorsementController::class, 'updatePremiumCoverageChange']);
    Route::post('policies/{policy}/endorsements/date', [EndorsementController::class, 'storeDateChange']);
    Route::patch('policies/{policy}/endorsements/date/{event}', [EndorsementController::class, 'updateDateChange']);
    Route::patch('policies/{policy}/endorsements/{event}', [EndorsementController::class, 'update']);
    Route::post('policies/{policy}/endorsements/{event}/void', [EndorsementController::class, 'void']);
    // Phase 9 — motor tariff admin CRUD.
    Route::get('motor-act-tariffs', [MotorActTariffController::class, 'index']);
    Route::post('motor-act-tariffs', [MotorActTariffController::class, 'store']);
    Route::patch('motor-act-tariffs/{tariff}', [MotorActTariffController::class, 'update']);
    Route::delete('motor-act-tariffs/{tariff}', [MotorActTariffController::class, 'destroy']);
    // Phase 6b — riders + beneficiaries sync (replace-all shape).
    Route::put('policies/{policy}/riders', [PolicyController::class, 'syncRiders']);
    Route::put('policies/{policy}/beneficiaries', [PolicyController::class, 'syncBeneficiaries']);
    // Phase 6b — multipart doc upload (in addition to the existing JSON store).
    Route::get('policies/{policy}/documents', [PolicyDocumentController::class, 'index']);
    Route::post('policies/{policy}/documents/upload', [PolicyDocumentController::class, 'upload']);
    Route::get('policies/{policy}/documents/{document}/download', [PolicyDocumentController::class, 'download']);

    // Carrier contact groups + email templates.
    Route::apiResource('carrier-contact-groups', CarrierContactGroupController::class)
        ->parameters(['carrier-contact-groups' => 'contactGroup']);
    Route::apiResource('email-templates', EmailTemplateController::class)
        ->parameters(['email-templates' => 'template']);

    // Recruitment links — create rotates the active link, delete revokes it.
    Route::get('recruitment-links', [RecruitmentLinkController::class, 'index']);
    Route::post('recruitment-links', [RecruitmentLinkController::class, 'store']);
    Route::delete('recruitment-links/{recruitmentLink}', [RecruitmentLinkController::class, 'destroy']);

    // Customer children: KYC docs + assignment history.
    Route::post('customers/{customer}/kyc-docs', [CustomerKycDocController::class, 'store']);
    Route::patch('customers/{customer}/kyc-docs/{kycDoc}/verify', [CustomerKycDocController::class, 'verify']);
    Route::delete('customers/{customer}/kyc-docs/{kycDoc}', [CustomerKycDocController::class, 'destroy']);
    Route::get('customers/{customer}/assignments', [CustomerAssignmentController::class, 'index']);
    Route::post('customers/{customer}/assignments', [CustomerAssignmentController::class, 'store']);
    Route::post('customers/{customer}/merge', [CustomerController::class, 'merge']);

    // Customer referral links — same shape as recruitment-links.
    Route::get('customer-referral-links', [CustomerReferralLinkController::class, 'index']);
    Route::post('customer-referral-links', [CustomerReferralLinkController::class, 'store']);
    Route::delete('customer-referral-links/{customerReferralLink}', [CustomerReferralLinkController::class, 'destroy']);

    // Policy children: payments + documents + lifecycle events.
    Route::get('policies/{policy}/payments', [PolicyPaymentController::class, 'index']);
    Route::get('policies/{policy}/installments', [PolicyPaymentController::class, 'installments']);
    Route::post('policies/{policy}/payments', [PolicyPaymentController::class, 'store']);
    Route::post('policies/{policy}/payments/{payment}/void', [PolicyPaymentController::class, 'void'])->whereNumber('payment');
    Route::post('policies/{policy}/payments/{payment}/settle', [PolicyPaymentController::class, 'settle'])->whereNumber('payment');
    Route::patch('policies/{policy}/payments/{payment}/proof', [PolicyPaymentController::class, 'updateProof'])->whereNumber('payment');
    Route::post('policies/{policy}/documents', [PolicyDocumentController::class, 'store']);
    Route::delete('policies/{policy}/documents/{document}', [PolicyDocumentController::class, 'destroy']);
    Route::get('policies/{policy}/events', [PolicyEventController::class, 'index']);
    Route::post('policies/{policy}/events', [PolicyEventController::class, 'store']);
    // Admin status override — set any status directly, bypassing the
    // single-step transition matrix (records a detailsUpdated audit event).
    Route::post('policies/{policy}/status', [PolicyEventController::class, 'overrideStatus']);
    // C-8 — Issue Policy modal endpoint. Thin sugar over the events store
    // that pre-shapes the payload for the IssuePolicyModal UI. See B5.
    Route::post('policies/{policy}/issue', [PolicyEventController::class, 'issue']);

    // Editable rebate ledger — inline edits from /commissions/rebates.
    Route::patch('policy-rebates/{rebate}', [PolicyRebateController::class, 'update']);

    // Support cases — quotation-shopping desk. docs/support-case-spec.md.
    // Status changes go through /transition only, so the server-side state
    // machine is always consulted (never a plain field on PATCH).
    Route::get('support-cases', [SupportCaseController::class, 'index']);
    Route::post('support-cases', [SupportCaseController::class, 'store']);
    // MUST precede {supportCase} so these literals aren't read as ids.
    Route::get('support-cases/assignable-users', [SupportCaseController::class, 'assignableUsers']);
    Route::get('support-cases/my-work', [SupportCaseController::class, 'myWork']);
    Route::get('support-cases/{supportCase}', [SupportCaseController::class, 'show']);
    Route::patch('support-cases/{supportCase}', [SupportCaseController::class, 'update']);
    Route::delete('support-cases/{supportCase}', [SupportCaseController::class, 'destroy']);
    Route::post('support-cases/{supportCase}/assign', [SupportCaseController::class, 'assign']);
    Route::post('support-cases/{supportCase}/transition', [SupportCaseController::class, 'transition']);
    Route::post('support-cases/{supportCase}/notes', [SupportCaseController::class, 'addNote']);
    Route::post('support-cases/{supportCase}/chases', [SupportCaseController::class, 'addChase']);
    // Case mail: ask insurers, forward the PDF they send back, read the thread.
    Route::get('support-cases/{supportCase}/mail', [SupportCaseController::class, 'mail']);
    // Re-attach a file already stored on the case instead of re-uploading it.
    Route::get('support-cases/{supportCase}/files', [SupportCaseController::class, 'files']);
    Route::post('support-cases/{supportCase}/documents', [SupportCaseController::class, 'uploadDocument']);
    Route::patch('support-cases/{supportCase}/files/{attachment}/select', [SupportCaseController::class, 'toggleSelected']);
    Route::post('support-cases/{supportCase}/files/{attachment}/reattach', [SupportCaseController::class, 'reattachFile']);
    Route::post('support-cases/{supportCase}/insurers/{insurer}/request-quote', [SupportCaseController::class, 'requestQuote']);
    // Ask several insurers in one action — each still gets its own thread.
    Route::post('support-cases/{supportCase}/request-quotes', [SupportCaseController::class, 'requestQuotes']);
    Route::post('support-cases/{supportCase}/forward-quote', [SupportCaseController::class, 'forwardQuote']);
    Route::get('support-cases/{supportCase}/attachments/{attachment}', [SupportCaseController::class, 'downloadAttachment']);

    // Campaigns — แคมเปญกระตุ้นยอด. Each of the 24 permission ticks gates the
    // endpoint it names; nothing is implied by role. Status changes go through
    // /actions only, so App\Support\CampaignStatus is always consulted.
    Route::get('campaigns', [CampaignController::class, 'index']);
    Route::post('campaigns', [CampaignController::class, 'store']);
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show']);
    Route::patch('campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::post('campaigns/{campaign}/actions', [CampaignController::class, 'actions']);
    Route::put('campaigns/{campaign}/products', [CampaignController::class, 'setProducts']);
    Route::get('campaigns/{campaign}/audience', [CampaignController::class, 'audience']);
    Route::post('campaigns/{campaign}/audience', [CampaignController::class, 'addAudience']);
    Route::delete('campaigns/{campaign}/audience/{agentId}', [CampaignController::class, 'removeAudience']);
    Route::get('campaigns/{campaign}/performance', [CampaignController::class, 'performance']);
    Route::get('campaigns/{campaign}/jobs', [CampaignController::class, 'jobs']);
    Route::post('campaigns/{campaign}/recalculate', [CampaignController::class, 'recalculate']);
    Route::get('campaigns/{campaign}/rewards', [CampaignController::class, 'rewards']);
    Route::post('campaigns/{campaign}/rewards/{redemption}/actions', [CampaignController::class, 'rewardAction']);
    // Delivery evidence — upload needs rewards.deliver, download rewards.view.
    Route::post('campaigns/{campaign}/rewards/{redemption}/proof', [CampaignController::class, 'uploadProof']);
    Route::get('campaigns/{campaign}/rewards/{redemption}/proof', [CampaignController::class, 'downloadProof']);
    Route::post('campaigns/{campaign}/settle', [CampaignController::class, 'settle']);
    Route::get('campaigns/{campaign}/events', [CampaignController::class, 'events']);
    // Call log (ประวัติการติดตาม) — view and write are separate ticks.
    Route::get('campaigns/{campaign}/calls', [CampaignController::class, 'calls']);
    Route::post('campaigns/{campaign}/calls', [CampaignController::class, 'logCall']);
    // Accounting export — CONFIRMED rewards only. Requires accounting.view in
    // addition to accounting.export (TC-27).
    Route::get('campaigns/{campaign}/accounting/export', [CampaignController::class, 'accountingExport']);
    // Handoff to the policy wizard — mirrors policies/{policy}/renewal-draft.
    Route::get('support-cases/{supportCase}/policy-draft', [SupportCaseController::class, 'policyDraft']);
    Route::post('support-cases/{supportCase}/send-to-draft', [SupportCaseController::class, 'sendToDraft']);
    Route::post('support-cases/{supportCase}/link-policy', [SupportCaseController::class, 'linkPolicy']);

    // Mail (Zoho-proxied). Bodies are Zoho-shaped — see useEmailApi.ts on the frontend.
    Route::prefix('mail')->group(function (): void {
        Route::post('send', [MailController::class, 'send']);
        Route::post('schedule', [MailController::class, 'schedule']);
        Route::delete('schedule/{scheduledMailId}', [MailController::class, 'cancelScheduled']);
        Route::post('attachments', [MailController::class, 'uploadAttachment']);
        Route::get('incoming', [MailController::class, 'incoming']);
    });

    // Reports — analytics endpoints ported from the insurehub_legacy v_* views.
    Route::prefix('reports')->group(function (): void {
        Route::get('dashboard-kpis', [ReportController::class, 'dashboardKpis']);
        Route::get('expiring-soon', [ReportController::class, 'expiringSoon']);
        Route::get('expiring-soon/pdf', [ReportController::class, 'expiringSoonPdf']);
        Route::get('active-policies', [ReportController::class, 'activePolicies']);
        Route::get('agent-performance', [ReportController::class, 'agentPerformance']);
        Route::get('product-performance', [ReportController::class, 'productPerformance']);
        Route::get('new-vs-renew-by-month', [ReportController::class, 'newVsRenewByMonth']);
        Route::get('cancellation-ledger', [ReportController::class, 'cancellationLedger']);
        Route::get('rebate-reconciliation', [ReportController::class, 'rebateReconciliation']);
        // Phase 8a — operational reports
        Route::get('freelook', [ReportController::class, 'freelook']);
        Route::get('mailing-pipeline', [ReportController::class, 'mailingPipeline']);
        Route::get('payment-history', [ReportController::class, 'paymentHistory']);
    });

    // Applications import failures triage queue (populated by insurehub:import).
    Route::get('import-failures', [ImportFailureController::class, 'index']);
    Route::get('import-failures/summary', [ImportFailureController::class, 'summary']);
    Route::patch('import-failures/{failure}/resolve', [ImportFailureController::class, 'resolve']);

    // Lookup tables (read-only).
    Route::prefix('lookups')->group(function (): void {
        Route::get('banks', [LookupController::class, 'banks']);
        Route::get('nationalities', [LookupController::class, 'nationalities']);
        Route::get('religions', [LookupController::class, 'religions']);
        Route::get('occupations', [LookupController::class, 'occupations']);
        Route::get('name-prefixes', [LookupController::class, 'prefixes']);
        Route::get('locations', [LookupController::class, 'locations']);
        Route::get('policy-statuses', [LookupController::class, 'policyStatuses']);
        Route::get('payment-methods', [LookupController::class, 'paymentMethods']);
        Route::get('motor-vehicles', [LookupController::class, 'motorVehicles']);
        Route::get('vehicle-brands', [LookupController::class, 'vehicleBrands']);
        Route::get('vehicle-models', [LookupController::class, 'vehicleModels']);
        Route::get('motor-market-groups', [LookupController::class, 'motorMarketGroups']);
    });
});
