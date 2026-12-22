SET NAMES utf8mb4;

-- Pause / long-term pastoral accompaniment: suppress daily absence tasks.
ALTER TABLE people
  ADD COLUMN care_followup_paused TINYINT(1) NOT NULL DEFAULT 0 AFTER retention_until;

ALTER TABLE people
  ADD COLUMN care_followup_paused_until DATE NULL AFTER care_followup_paused;
