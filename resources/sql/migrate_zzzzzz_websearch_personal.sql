-- Web search, v6: per-account site preferences, lenses, submitted sites, and
-- the pages that use them.
--
--   websearch_site_pref    one row per account and host: boost, lower, block
--                          or pin that host in the account's results
--   websearch_lens         a named set of rules; owner_id NULL is a lens the
--                          admins made for everyone, otherwise the member's own
--   websearch_submission   a site a member suggested, waiting for an admin
--
-- Pages: Search preferences and Submit a site (members), Explore (everyone),
-- and Admin -> Web search (submissions to review, site-wide lenses).
-- Idempotent; `tools/module.php purge websearch` drops it all.

CREATE TABLE IF NOT EXISTS `websearch_site_pref` (
    `user_id`    BINARY(16)   NOT NULL,
    `host`       VARCHAR(253) NOT NULL,
    `action`     ENUM('boost','lower','block','pin') NOT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`user_id`, `host`),
    CONSTRAINT `fk_websearch_site_pref_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `websearch_lens` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_id`    BINARY(16)   NULL,
    `name`        VARCHAR(64)  NOT NULL,
    `description` VARCHAR(255) NOT NULL DEFAULT '',
    `rules`       TEXT         NOT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_websearch_lens_owner` (`owner_id`),
    CONSTRAINT `fk_websearch_lens_owner` FOREIGN KEY (`owner_id`) REFERENCES `user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `websearch_submission` (
    `id`          INT UNSIGNED  NOT NULL AUTO_INCREMENT,
    `user_id`     BINARY(16)    NULL,
    `url`         VARCHAR(2048) NOT NULL,
    `note`        VARCHAR(500)  NOT NULL DEFAULT '',
    `status`      ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    `created_at`  TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `reviewed_by` BINARY(16)    NULL,
    `reviewed_at` TIMESTAMP     NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    KEY `idx_websearch_submission_status` (`status`, `created_at`),
    KEY `idx_websearch_submission_user` (`user_id`),
    CONSTRAINT `fk_websearch_submission_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_websearch_submission_reviewer` FOREIGN KEY (`reviewed_by`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A starter lens for everyone: the small web, without the giants.
INSERT INTO `websearch_lens` (owner_id, name, description, rules)
SELECT NULL, 'Small web', 'Personal sites and blogs first; the biggest platforms lowered.',
       'lower youtube.com\nlower facebook.com\nlower twitter.com\nlower x.com\nlower instagram.com\nlower tiktok.com\nlower linkedin.com\nlower pinterest.com\nlower medium.com\nlower quora.com\nlower amazon.com\nlower reddit.com\nboost wiby.me\nboost ooh.directory\nboost indieblog.page'
 WHERE NOT EXISTS (SELECT 1 FROM `websearch_lens` WHERE owner_id IS NULL AND name = 'Small web');

-- ── Pages ────────────────────────────────────────────────────────────────────
INSERT IGNORE INTO `page` (url_id, i18n, file_name, template, controller, hidden, comments)
VALUES
    ('WORDING_WEB_PREFS',       1, 'web_prefs',       1, 1, 0, 0),
    ('WORDING_WEB_SUBMIT',      1, 'web_submit',      1, 1, 0, 0),
    ('WORDING_WEB_EXPLORE',     1, 'web_explore',     1, 1, 0, 0),
    ('WORDING_ADMIN_WEBSEARCH', 1, 'admin_websearch', 1, 1, 0, 0);

UPDATE `page` SET `module` = 'websearch'
 WHERE `module` = '' AND `file_name` IN ('web_prefs', 'web_submit', 'web_explore', 'admin_websearch');

INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT id, id FROM `page`
 WHERE url_id IN ('WORDING_WEB_PREFS', 'WORDING_WEB_SUBMIT', 'WORDING_WEB_EXPLORE', 'WORDING_ADMIN_WEBSEARCH');
-- The admin page sits under the admin root: that gates it and puts its
-- template in admin/.
INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT a.id, d.id FROM `page` a, `page` d
 WHERE a.url_id = 'WORDING_ADMIN' AND d.url_id = 'WORDING_ADMIN_WEBSEARCH';

INSERT IGNORE INTO `page_meta` (page_id, title, description)
SELECT id, '', '' FROM `page`
 WHERE url_id IN ('WORDING_WEB_PREFS', 'WORDING_WEB_SUBMIT', 'WORDING_WEB_EXPLORE', 'WORDING_ADMIN_WEBSEARCH');

-- Explore is a public page worth indexing; the others are personal or admin.
INSERT IGNORE INTO `page_robots` (page_id, `index`, follow)
SELECT id, IF(url_id = 'WORDING_WEB_EXPLORE', 1, 0), IF(url_id = 'WORDING_WEB_EXPLORE', 1, 0) FROM `page`
 WHERE url_id IN ('WORDING_WEB_PREFS', 'WORDING_WEB_SUBMIT', 'WORDING_WEB_EXPLORE', 'WORDING_ADMIN_WEBSEARCH');

-- ── Admin navbar link ────────────────────────────────────────────────────────
SET @wsadmin_page := (SELECT id FROM `page` WHERE url_id = 'WORDING_ADMIN_WEBSEARCH' LIMIT 1);
SET @wsadmin_navbar := (SELECT id FROM `navbar` WHERE name = 'admin' LIMIT 1);
SET @wsadmin_pin := COALESCE(
    (SELECT e.pin_id FROM `navbar_entry` e
       JOIN `navbar_pin` np ON np.id = e.pin_id
      WHERE np.navbar_id = @wsadmin_navbar AND e.name = 'WORDING_ADMIN_USERS' LIMIT 1),
    (SELECT id FROM `navbar_pin` WHERE navbar_id = @wsadmin_navbar AND sort_mode = 0 ORDER BY sort_order ASC, id ASC LIMIT 1),
    (SELECT id FROM `navbar_pin` WHERE navbar_id = @wsadmin_navbar ORDER BY sort_order DESC, id DESC LIMIT 1)
);
SET @wsadmin_existing := (
    SELECT ni.id FROM `navbar_internal` ni
      JOIN `navbar_entry` e  ON e.id = ni.id
      JOIN `navbar_pin`   np ON np.id = e.pin_id
     WHERE ni.page_id = @wsadmin_page AND np.navbar_id = @wsadmin_navbar LIMIT 1
);
INSERT INTO `navbar_entry_ids` (id)
SELECT NULL WHERE @wsadmin_page IS NOT NULL AND @wsadmin_pin IS NOT NULL AND @wsadmin_existing IS NULL;
SET @wsadmin_nav := COALESCE(@wsadmin_existing, LAST_INSERT_ID());
INSERT IGNORE INTO `navbar_entry` (id, pin_id, internal, name, i18n, active, sort_order)
SELECT @wsadmin_nav, @wsadmin_pin, 1, 'WORDING_ADMIN_WEBSEARCH', 1, 1, 0
 WHERE @wsadmin_page IS NOT NULL AND @wsadmin_pin IS NOT NULL AND @wsadmin_nav IS NOT NULL;
INSERT IGNORE INTO `navbar_internal` (id, page_id)
SELECT @wsadmin_nav, @wsadmin_page
 WHERE @wsadmin_page IS NOT NULL AND @wsadmin_nav IS NOT NULL;
