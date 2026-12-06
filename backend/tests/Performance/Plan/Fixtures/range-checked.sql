SELECT s.id, e.id FROM subscription s JOIN entry e ON e.id < s.feed_id OR e.feed_id = s.id WHERE s.user_id = 1
