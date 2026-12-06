DELETE c0 FROM canonical_item c0 WHERE NOT EXISTS (SELECT 1 FROM entry e0 WHERE e0.canonical_item_id = c0.id)
