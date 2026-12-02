-- R-2 fix: GM group-masters mis-collapsed as installments kept a base-only
-- main_premium, causing a false "ชำระเกิน". Set premium columns to the group sum
-- (= total_premium_paid, reconciled to source SUM(Main_Premium)). net from source.
-- Also delete the bogus 1-row installment schedule on 21780 (premium_mode=annual,
-- so it should have no schedule; its payments are already unlinked / NULL).
START TRANSACTION;
UPDATE policies SET main_premium=3375695.00, net_premium=3154855.14, annual_premium=3375695.00 WHERE id=19784 AND policy_no='GM 62';
UPDATE policies SET main_premium=605600.00,  net_premium=565981.31,  annual_premium=605600.00  WHERE id=19820 AND policy_no='GM 63';
UPDATE policies SET main_premium=4376742.00, net_premium=4090413.08, annual_premium=4376742.00 WHERE id=20848 AND policy_no='GM 64';
UPDATE policies SET main_premium=5407806.00, net_premium=5054024.31, annual_premium=5407806.00 WHERE id=21485 AND policy_no='GM 65';
UPDATE policies SET main_premium=2486927.00, net_premium=2324230.84, annual_premium=2486927.00 WHERE id=21780 AND policy_no='GM64';
-- R-2b: clear the bogus installment row on 21780 (annual policy, no schedule expected)
DELETE FROM policy_installments WHERE policy_id=21780;
COMMIT;
