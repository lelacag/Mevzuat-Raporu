ALTER TABLE rps_email_invites NOWAIT
    ADD COLUMN IF NOT EXISTS claim_token CHAR(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    ADD COLUMN IF NOT EXISTS recipient_move VARCHAR(8) DEFAULT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS idx_rps_email_claim ON rps_email_invites (claim_token);
-- New email links use a separate secret, never exposed on the sender's management page.
-- Guests can lock one move via a CSRF-protected POST. No result or first move is revealed.
-- Verified registration with the invited email is still required to claim and reveal.
-- Pre-existing email links remain claimable after sign-in; guest play needs a new invitation.
