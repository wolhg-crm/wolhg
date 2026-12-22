SET NAMES utf8mb4;

-- Pastoral card photo used to recognise people at home-group meetings.
ALTER TABLE people
  ADD COLUMN photo_path VARCHAR(255) NULL AFTER telegram;
