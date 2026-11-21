-- Restore the original summer menu branches and the verified local Remontes photo.
SET NAMES utf8mb4;
START TRANSACTION;

SET @summer = (
  SELECT m.id FROM menu_items m
  JOIN menu_items p ON p.id = m.parent_id
  WHERE p.parent_id IS NULL AND p.target_value = '/#activities'
    AND m.link_type = 'anchor'
    AND (m.target_value = '/#tours' OR m.label = 'Actividades de verano')
  ORDER BY m.id LIMIT 1
);

INSERT INTO menu_items (parent_id, label, link_type, target_value, display_order, published)
SELECT @summer, source.label, 'anchor', source.target, source.position, 1
FROM (
  SELECT 'MTB' AS label, '/#bike' AS target, 3 AS position
  UNION ALL SELECT '4×4', '/#4x4', 4
  UNION ALL SELECT 'Vía Ferrata', '/#via-ferrata', 6
) source
WHERE @summer IS NOT NULL AND NOT EXISTS (
  SELECT 1 FROM menu_items WHERE parent_id = @summer AND target_value = source.target
);

UPDATE menu_items
SET published = 1, publish_at = NULL, unpublish_at = NULL
WHERE parent_id = @summer AND link_type = 'anchor'
  AND target_value IN ('/#bike', '/#4x4', '/#via-ferrata');

UPDATE menu_items item
JOIN menu_items branch ON branch.id = item.parent_id
JOIN activities activity ON activity.id = item.target_value
SET item.published = 1, item.publish_at = NULL, item.unpublish_at = NULL
WHERE branch.parent_id = @summer AND item.link_type = 'activity'
  AND ((branch.target_value = '/#bike' AND activity.id IN ('ebike-forn-canillo','ebike-llosada','ebike-arcalis','remontes-btt'))
    OR (branch.target_value = '/#4x4' AND activity.id IN ('lagos-off-road','4x4-tor','pic-negre'))
    OR (branch.target_value = '/#via-ferrata' AND activity.id IN ('via-ferrata-iniciacion','via-ferrata-avanzado')));

INSERT INTO menu_items (parent_id, label, link_type, target_value, display_order, published)
SELECT branch.id, source.label, 'activity', activity.id, source.position, 1
FROM (
  SELECT '/#bike' AS target, 'ebike-forn-canillo' AS slug, 'E-Bike-Enduro Forn de Canillo' AS label, 1 AS position
  UNION ALL SELECT '/#bike', 'ebike-llosada', 'Enduro en Llosada', 2
  UNION ALL SELECT '/#bike', 'ebike-arcalis', 'E-Bike-Enduro-Arcalís All Mountain', 3
  UNION ALL SELECT '/#bike', 'remontes-btt', 'Remontes-BTT-E-bike', 4
  UNION ALL SELECT '/#4x4', 'lagos-off-road', 'Lagos Off Road', 1
  UNION ALL SELECT '/#4x4', '4x4-tor', 'Tor Off Road', 2
  UNION ALL SELECT '/#4x4', 'pic-negre', 'Pic Negre Off Road', 3
  UNION ALL SELECT '/#via-ferrata', 'via-ferrata-iniciacion', 'Vía Ferrata Iniciación', 1
  UNION ALL SELECT '/#via-ferrata', 'via-ferrata-avanzado', 'Vía Ferrata Avanzado', 2
) source
JOIN menu_items branch ON branch.parent_id = @summer AND branch.target_value = source.target AND branch.link_type = 'anchor'
JOIN activities activity ON activity.id = source.slug
WHERE NOT EXISTS (
  SELECT 1 FROM menu_items item WHERE item.parent_id = branch.id
    AND item.link_type = 'activity' AND item.target_value = activity.id
);

SET @old_photo = 'https://i-wildland.com/wp-content/uploads/2020/04/portella-del-forn-canillo-800x533.jpg';
SET @local_photo = '/api/uploads/372adc76cead076db8ff38ed2138f351.webp';

UPDATE activities SET image_url = @local_photo WHERE id = 'remontes-btt' AND image_url = @old_photo;
UPDATE activity_images SET image_url = @local_photo WHERE activity_id = 'remontes-btt' AND image_url = @old_photo;

COMMIT;
