ALTER TABLE payments
    ADD COLUMN IF NOT EXISTS cheque_number VARCHAR(40) NULL;

ALTER TABLE payments
    ADD COLUMN IF NOT EXISTS cheque_number_status VARCHAR(20) NULL;

ALTER TABLE payments
    ADD COLUMN IF NOT EXISTS receipt_key VARCHAR(40) NULL;

ALTER TABLE payments
    DROP CONSTRAINT IF EXISTS payments_cheque_status_check;

ALTER TABLE payments
    ADD CONSTRAINT payments_cheque_status_check
    CHECK (
        (cheque_number_status IS NULL AND cheque_number IS NULL)
        OR (cheque_number_status = 'retained' AND cheque_number IS NOT NULL)
        OR (cheque_number_status = 'not_retained' AND cheque_number IS NULL)
    );

CREATE INDEX IF NOT EXISTS payments_user_receipt_key_idx
    ON payments (user_id, receipt_key);

ALTER TABLE company_payments
    ADD COLUMN IF NOT EXISTS cheque_number VARCHAR(40) NULL;

ALTER TABLE company_payments
    ADD COLUMN IF NOT EXISTS cheque_number_status VARCHAR(20) NULL;

ALTER TABLE company_payments
    ADD COLUMN IF NOT EXISTS receipt_key VARCHAR(40) NULL;

ALTER TABLE company_payments
    DROP CONSTRAINT IF EXISTS company_payments_cheque_status_check;

ALTER TABLE company_payments
    ADD CONSTRAINT company_payments_cheque_status_check
    CHECK (
        (cheque_number_status IS NULL AND cheque_number IS NULL)
        OR (cheque_number_status = 'retained' AND cheque_number IS NOT NULL)
        OR (cheque_number_status = 'not_retained' AND cheque_number IS NULL)
    );

CREATE INDEX IF NOT EXISTS company_payments_user_receipt_key_idx
    ON company_payments (user_id, receipt_key);
