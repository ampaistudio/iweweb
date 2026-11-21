-- Rename the Spanish menu button without changing its activity destination.
SET NAMES utf8mb4;
UPDATE menu_items
SET label = 'Esquí Safari All Inclusive'
WHERE link_type = 'activity' AND target_value = 'esqui-dia'
  AND LOWER(TRIM(REGEXP_REPLACE(label, '[[:space:]]+', ' '))) IN ('esquí tour full day', 'esqui tour full day');
