-- ============================================================
-- AstrX migration: two example lenses offered by the site
-- ============================================================
-- A lens is a named set of rules a visitor picks from the Lens menu of the
-- web search page (boost, lower, block, pin or only, then a site). The site
-- had none, so the menu never showed and nobody could see what one does.
-- These two are examples; edit or delete them in Admin → Web search.
-- Each is added only when the site has no lens of that name.
-- ============================================================

INSERT INTO `websearch_lens` (`owner_id`, `name`, `description`, `rules`)
SELECT NULL, 'No social media', 'Hides the big social networks.',
       'block facebook.com\nblock instagram.com\nblock x.com\nblock twitter.com\nblock tiktok.com\nblock pinterest.com\nblock linkedin.com'
 WHERE NOT EXISTS (SELECT 1 FROM `websearch_lens` WHERE `owner_id` IS NULL AND `name` = 'No social media');

INSERT INTO `websearch_lens` (`owner_id`, `name`, `description`, `rules`)
SELECT NULL, 'Documentation', 'Puts reference documentation first.',
       'boost developer.mozilla.org\nboost docs.python.org\nboost doc.rust-lang.org\nboost wiki.archlinux.org\nboost man7.org\nboost en.cppreference.com\nlower pinterest.com'
 WHERE NOT EXISTS (SELECT 1 FROM `websearch_lens` WHERE `owner_id` IS NULL AND `name` = 'Documentation');
