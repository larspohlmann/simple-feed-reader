SELECT e0_.id, e0_.title FROM entry e0_ INNER JOIN subscription s1_ ON s1_.feed_id = e0_.feed_id WHERE s1_.user_id = 2 AND e0_.parent_id IS NULL ORDER BY e0_.published_at DESC, e0_.id DESC LIMIT 50
