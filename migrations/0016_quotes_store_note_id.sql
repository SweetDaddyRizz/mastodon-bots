-- quotes.activity_id used to hold the id of the Create that delivered a quote,
-- but a Delete names the quoting Note, so deleted quotes were never removed.
-- New rows store the Note id. Mastodon and most servers id a Create as
-- "<note id>/activity", so strip that suffix from existing rows to match.
UPDATE quotes
   SET activity_id = substr(activity_id, 1, length(activity_id) - length('/activity'))
 WHERE activity_id LIKE '%/activity';
