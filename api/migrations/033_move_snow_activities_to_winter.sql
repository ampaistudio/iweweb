-- Move the two misplaced direct snow links without changing their destinations.
SET NAMES utf8mb4;
START TRANSACTION;

UPDATE menu_items item
JOIN menu_items summer ON summer.id = item.parent_id
JOIN menu_items activities_root ON activities_root.id = summer.parent_id
JOIN menu_items winter ON winter.parent_id = activities_root.id
  AND winter.link_type = 'anchor' AND winter.target_value = '/#esqui-snow'
SET item.parent_id = winter.id,
    item.display_order = CASE item.target_value WHEN 'esqui-montana' THEN 4 ELSE 5 END
WHERE activities_root.parent_id IS NULL AND activities_root.target_value = '/#activities'
  AND summer.link_type = 'anchor' AND summer.label = 'Actividades de verano'
  AND item.link_type = 'activity' AND item.target_value IN ('esqui-montana', 'raquetas-nieve');

COMMIT;
