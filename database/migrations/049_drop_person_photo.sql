SET NAMES utf8mb4;

-- Member photos are withdrawn: drop the stored path. Files are purged in PHP.
ALTER TABLE people
  DROP COLUMN photo_path;
