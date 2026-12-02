-- Remove the throwaway installment test policy (id 21810, A2612020001) + children,
-- created during the live-probe session. imported_from_legacy=0 (not migration data).
START TRANSACTION;
DELETE FROM policy_payments     WHERE policy_id = 21810;
DELETE FROM policy_events       WHERE policy_id = 21810;
DELETE FROM policy_installments WHERE policy_id = 21810;
DELETE FROM policy_rebates      WHERE policy_id = 21810;
DELETE FROM policies            WHERE id = 21810 AND imported_from_legacy = 0;
COMMIT;
