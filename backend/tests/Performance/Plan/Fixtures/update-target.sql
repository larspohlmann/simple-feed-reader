UPDATE trending_story_entry IGNORE INDEX (PRIMARY) SET joined_at = '2026-01-01 00:00:00' WHERE article_site LIKE '%x%'
