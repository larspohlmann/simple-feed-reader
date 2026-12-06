SELECT dt.feed_id, dt.entry_count FROM (SELECT e0_.feed_id AS feed_id, COUNT(*) AS entry_count FROM entry e0_ WHERE e0_.feed_id < 50 GROUP BY e0_.feed_id) dt WHERE dt.entry_count > 3
