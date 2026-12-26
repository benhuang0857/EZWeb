<?php
/**
 * EZWeb site cleanup: scans a WordPress site for junk and removes what the
 * caller asks for. Runs inside the site's wpcli container as
 * `wp eval-file -` (source on stdin), driven by app/sites/cleanup.py.
 *
 * Input: cleanup.py fills in the base64_decode(...) placeholder below with a
 * base64-encoded JSON object:
 *   action   null | "db" | "media" | "folders" | "tables" | "autoload"
 *   params   the action's input (see each ezweb_cl_do_* function)
 *   sections which scans to run after the action: "db", "media",
 *            "folders", "tables", "autoload"
 * Output: one line "EZWEB_CLEANUP_JSON:" + {"action": ..., "report": ...}.
 * Anything before the marker (plugin notices) is ignored by the caller.
 *
 * The caller decides *what* may be removed (it only sends names it got from
 * a scan), but every action re-checks its input here as well: names must
 * still exist and still qualify, and paths must stay inside their base
 * directory. Nothing in here takes SQL or a path from the caller unchecked.
 *
 * Must stay PHP 7.4 compatible: that is what the wpcli image runs.
 */

global $wpdb;
@set_time_limit(0);

$ezweb_cl_args = json_decode(base64_decode('EZWEB_ARGS'), true);
if (!is_array($ezweb_cl_args)) {
    $ezweb_cl_args = array();
}

// ── Shared ──────────────────────────────────────────────────────────────────

function ezweb_cl_dir_size($dir) {
    $size = 0;
    $files = 0;
    try {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $f) {
            if ($f->isFile() && !$f->isLink()) {
                $size += $f->getSize();
                $files++;
            }
        }
    } catch (Exception $e) {
        // unreadable subdirectory: report what could be counted
    }
    return array($size, $files);
}

/** Deletes $dir recursively. Symlinks are removed, never followed. */
function ezweb_cl_rmtree($dir) {
    if (is_link($dir)) {
        return @unlink($dir);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $f) {
        $p = $f->getPathname();
        if ($f->isLink() || !$f->isDir()) {
            @unlink($p);
        } else {
            @rmdir($p);
        }
    }
    return @rmdir($dir);
}

/** True if $name is a plain directory directly inside $base. */
function ezweb_cl_is_direct_child($base, $name) {
    if (!is_string($name) || $name === '' || $name[0] === '.' || strpbrk($name, "/\\\0") !== false) {
        return false;
    }
    $path = $base . '/' . $name;
    if (is_link($path) || !is_dir($path)) {
        return false;
    }
    return realpath(dirname($path)) === realpath($base);
}

// ── Database junk ───────────────────────────────────────────────────────────

function ezweb_cl_db_queries() {
    global $wpdb;
    $now = time();
    $t1 = $wpdb->esc_like('_transient_timeout_') . '%';
    $t2 = $wpdb->esc_like('_site_transient_timeout_') . '%';
    return array(
        'revisions'          => "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'revision'",
        'auto_drafts'        => "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'auto-draft'",
        'trash_posts'        => "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'trash'",
        'spam_comments'      => "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'spam'",
        'trash_comments'     => "SELECT comment_ID FROM {$wpdb->comments} WHERE comment_approved = 'trash'",
        'expired_transients' => $wpdb->prepare(
            "SELECT option_id FROM {$wpdb->options} WHERE (option_name LIKE %s OR option_name LIKE %s) AND CAST(option_value AS UNSIGNED) < %d",
            $t1, $t2, $now
        ),
    );
}

function ezweb_cl_scan_db() {
    global $wpdb;
    $counts = array();
    foreach (ezweb_cl_db_queries() as $key => $sql) {
        $counts[$key] = (int) $wpdb->get_var('SELECT COUNT(*) FROM (' . $sql . ') t');
    }
    return $counts;
}

/** params: {"categories": [...]} — returns {category: deleted count}. */
function ezweb_cl_do_db($params) {
    global $wpdb;
    $queries = ezweb_cl_db_queries();
    $deleted = array();
    foreach ((array) ($params['categories'] ?? array()) as $cat) {
        if (!isset($queries[$cat])) {
            continue;
        }
        if ($cat === 'expired_transients') {
            $before = (int) $wpdb->get_var('SELECT COUNT(*) FROM (' . $queries[$cat] . ') t');
            delete_expired_transients(true);
            $after = (int) $wpdb->get_var('SELECT COUNT(*) FROM (' . $queries[$cat] . ') t');
            $deleted[$cat] = max(0, $before - $after);
            continue;
        }
        $n = 0;
        foreach ($wpdb->get_col($queries[$cat]) as $id) {
            if ($cat === 'spam_comments' || $cat === 'trash_comments') {
                $ok = wp_delete_comment((int) $id, true);
            } else {
                $ok = wp_delete_post((int) $id, true);
            }
            if ($ok) {
                $n++;
            }
        }
        $deleted[$cat] = $n;
    }
    return array('deleted' => $deleted);
}

// ── Orphan media ────────────────────────────────────────────────────────────

const EZWEB_CL_MEDIA_EXT = array(
    'jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico', 'heic', 'avif',
    'mp4', 'mov', 'avi', 'wmv', 'webm', 'mkv', 'flv', 'm4v',
    'mp3', 'wav', 'ogg', 'flac', 'm4a', 'wma',
    'pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
);
const EZWEB_CL_IMAGE_EXT = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'bmp', 'ico');
const EZWEB_CL_VIDEO_EXT = array('mp4', 'mov', 'avi', 'wmv', 'webm', 'mkv', 'flv', 'm4v');
const EZWEB_CL_DOC_EXT = array('pdf', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx');

// Directories (at any depth below uploads) that belong to plugins or hold
// deliberately kept files. Their contents are never reported.
const EZWEB_CL_EXCLUDED_DIRS = array(
    'old_files', 'old', 'archive', 'archives', '_archive', 'backup_files',
    'backup', 'backups', 'cache', 'wc-logs', 'woocommerce_uploads',
    'sucuri', 'updraft', 'updraftplus', 'wp-migrate-db', 'wpvivid',
    'aiowps_backups', 'backupbuddy_backups', 'backwpup', 'duplicator',
    'pb_backupbuddy', 'snapshots', 'wp-clone', 'ithemes-security',
    'wordfence', 'wpallimport', 'wpallexport', 'smush', 'ewww',
    'shortpixelbackups', 'elementor', 'bb-plugin', 'divi', 'et-cache',
    'gravity_forms', 'formidable', 'wpforms', 'fonts', 'revslider',
    'js_composer', 'sites', 'ai1wm-backups',
);

/**
 * A file's "stem": directory + name with extension(s) and the suffixes
 * WordPress and image plugins add to derived files (-300x200, -scaled,
 * -rotated, -e1234567890123 edits, -jpg.webp conversions) stripped. Every
 * derived file of an image shares its original's stem, so a file whose stem
 * is in use is never reported — this errs towards keeping files.
 */
function ezweb_cl_stem($rel) {
    $dir = dirname($rel);
    $name = basename($rel);
    $name = preg_replace('/(\.[A-Za-z0-9]{2,5}){1,2}$/', '', $name);
    do {
        $prev = $name;
        $name = preg_replace('/-(\d+x\d+|scaled|rotated|e\d{10,}|jpe?g|png|gif)$/i', '', $name);
    } while ($name !== $prev && $name !== '');
    return strtolower(($dir === '.' ? '' : $dir . '/') . $name);
}

function ezweb_cl_add_used(&$used, $rel) {
    $rel = rawurldecode(trim((string) $rel));
    $rel = preg_replace('/[?#].*$/', '', $rel);
    $rel = ltrim($rel, '/');
    if ($rel !== '') {
        $used[ezweb_cl_stem($rel)] = true;
    }
}

/**
 * Runs $sql page by page. It must select `id, v`, filter `id > %d` (its
 * first placeholder) and end in "ORDER BY id LIMIT 500"; $args fill the
 * placeholders after the first.
 */
function ezweb_cl_each_row($sql, $args, $cb) {
    global $wpdb;
    $last = 0;
    do {
        $rows = $wpdb->get_results($wpdb->prepare($sql, array_merge(array($last), $args)), ARRAY_A);
        foreach ((array) $rows as $r) {
            $last = (int) $r['id'];
            if ($r['v'] !== null && $r['v'] !== '') {
                $cb($r);
            }
        }
    } while ($rows && count($rows) === 500);
}

/**
 * Stems of every uploads file the site uses: all attachment files (original,
 * every size, edit backups, converted sources) plus every uploads URL that
 * appears in post content, post/term/user meta or options.
 */
function ezweb_cl_collect_used($uploads_url_path) {
    global $wpdb;
    $used = array();

    // Attachments.
    $dirs = array();
    $backups = array();
    ezweb_cl_each_row(
        "SELECT meta_id AS id, post_id, meta_key, meta_value AS v FROM {$wpdb->postmeta}
         WHERE meta_id > %d AND meta_key IN ('_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes')
         ORDER BY meta_id LIMIT 500",
        array(),
        function ($r) use (&$used, &$dirs, &$backups) {
            $pid = (int) $r['post_id'];
            if ($r['meta_key'] === '_wp_attached_file') {
                ezweb_cl_add_used($used, $r['v']);
                $d = dirname($r['v']);
                $dirs[$pid] = $d === '.' ? '' : $d . '/';
                return;
            }
            $meta = @unserialize($r['v'], array('allowed_classes' => false));
            if (!is_array($meta)) {
                return;
            }
            if ($r['meta_key'] === '_wp_attachment_backup_sizes') {
                foreach ($meta as $b) {
                    if (is_array($b) && !empty($b['file'])) {
                        $backups[] = array($pid, $b['file']);
                    }
                }
                return;
            }
            $base = '';
            if (!empty($meta['file']) && is_string($meta['file'])) {
                ezweb_cl_add_used($used, $meta['file']);
                $d = dirname($meta['file']);
                $base = $d === '.' ? '' : $d . '/';
            }
            if (!empty($meta['original_image']) && is_string($meta['original_image'])) {
                ezweb_cl_add_used($used, $base . $meta['original_image']);
            }
            $lists = array();
            if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
                $lists = $meta['sizes'];
            }
            if (!empty($meta['sources']) && is_array($meta['sources'])) {
                $lists[] = array('sources' => $meta['sources']);
            }
            foreach ($lists as $size) {
                if (!is_array($size)) {
                    continue;
                }
                if (!empty($size['file']) && is_string($size['file'])) {
                    ezweb_cl_add_used($used, $base . $size['file']);
                }
                if (!empty($size['sources']) && is_array($size['sources'])) {
                    foreach ($size['sources'] as $src) {
                        if (is_array($src) && !empty($src['file']) && is_string($src['file'])) {
                            ezweb_cl_add_used($used, $base . $src['file']);
                        }
                    }
                }
            }
        }
    );
    foreach ($backups as $b) {
        ezweb_cl_add_used($used, ($dirs[$b[0]] ?? '') . $b[1]);
    }

    // uploads URLs in content and settings. Matched loosely on "uploads"
    // so JSON-escaped URLs (Elementor stores "wp-content\/uploads\/...")
    // are found too; the regex below does the exact match.
    $needle = preg_quote(trim($uploads_url_path, '/'), '#');
    $re = '#' . $needle . '/([^\s\'"<>\\\\(){}\[\],]+)#i';
    $scan = function ($r) use (&$used, $re) {
        $text = str_replace('\\/', '/', $r['v']);
        if (preg_match_all($re, $text, $m)) {
            foreach ($m[1] as $p) {
                ezweb_cl_add_used($used, $p);
            }
        }
    };
    $sources = array(
        "SELECT ID AS id, post_content AS v FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_content LIKE %s ORDER BY ID LIMIT 500",
        "SELECT ID AS id, post_excerpt AS v FROM {$wpdb->posts} WHERE ID > %d AND post_type <> 'revision' AND post_excerpt LIKE %s ORDER BY ID LIMIT 500",
        "SELECT meta_id AS id, meta_value AS v FROM {$wpdb->postmeta} WHERE meta_id > %d AND meta_value LIKE %s ORDER BY meta_id LIMIT 500",
        "SELECT option_id AS id, option_value AS v FROM {$wpdb->options} WHERE option_id > %d AND option_value LIKE %s ORDER BY option_id LIMIT 500",
        "SELECT meta_id AS id, meta_value AS v FROM {$wpdb->termmeta} WHERE meta_id > %d AND meta_value LIKE %s ORDER BY meta_id LIMIT 500",
        "SELECT umeta_id AS id, meta_value AS v FROM {$wpdb->usermeta} WHERE umeta_id > %d AND meta_value LIKE %s ORDER BY umeta_id LIMIT 500",
        "SELECT comment_ID AS id, comment_content AS v FROM {$wpdb->comments} WHERE comment_ID > %d AND comment_content LIKE %s ORDER BY comment_ID LIMIT 500",
    );
    foreach ($sources as $sql) {
        ezweb_cl_each_row($sql, array('%uploads%'), $scan);
    }
    return $used;
}

/**
 * safe   : image, older than 180 days, under 1 MB
 * low    : older than 90 days (large files: older than 180 days)
 * medium : 30–90 days; documents and videos older than 180 days
 * high   : newer than 30 days; documents and videos; anything outside the
 *          year/month folders (those belong to themes or plugins that keep
 *          their own records of the files)
 */
function ezweb_cl_risk($rel, $ext, $size, $age_days) {
    if (!preg_match('#^\d{4}/\d{2}/#', $rel)) {
        return 'high';
    }
    $sensitive = in_array($ext, EZWEB_CL_DOC_EXT, true) || in_array($ext, EZWEB_CL_VIDEO_EXT, true);
    if ($sensitive) {
        return $age_days > 180 ? 'medium' : 'high';
    }
    if ($age_days > 180 && $size < 1048576 && in_array($ext, EZWEB_CL_IMAGE_EXT, true)) {
        return 'safe';
    }
    if ($size > 5242880) {
        return $age_days > 180 ? 'low' : ($age_days > 90 ? 'medium' : 'high');
    }
    if ($age_days > 90) {
        return 'low';
    }
    return $age_days > 30 ? 'medium' : 'high';
}

/** Returns [base dir, orphan list, totals] or [null, error message]. */
function ezweb_cl_find_orphans() {
    if (is_multisite()) {
        return array(null, '多站台（multisite）安裝不支援孤立媒體掃描。');
    }
    $up = wp_get_upload_dir();
    $base = rtrim($up['basedir'], '/');
    if (!is_dir($base)) {
        return array(null, 'uploads 目錄不存在');
    }
    $url_path = (string) wp_parse_url($up['baseurl'], PHP_URL_PATH);
    if ($url_path === '') {
        $url_path = '/wp-content/uploads';
    }
    $used = ezweb_cl_collect_used($url_path);

    $now = time();
    $orphans = array();
    $total_files = 0;
    $total_size = 0;
    $skipped = 0;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($it as $f) {
        if (!$f->isFile() || $f->isLink()) {
            continue;
        }
        $rel = substr($f->getPathname(), strlen($base) + 1);
        $ext = strtolower($f->getExtension());
        if (!in_array($ext, EZWEB_CL_MEDIA_EXT, true)) {
            continue;
        }
        $size = $f->getSize();
        $total_files++;
        $total_size += $size;

        $parts = explode('/', strtolower($rel));
        array_pop($parts);
        $excluded = false;
        foreach ($parts as $p) {
            if ($p === '' || $p[0] === '.' || in_array($p, EZWEB_CL_EXCLUDED_DIRS, true)) {
                $excluded = true;
                break;
            }
        }
        if ($excluded) {
            $skipped++;
            continue;
        }
        if (isset($used[ezweb_cl_stem($rel)])) {
            continue;
        }
        $age = (int) floor(($now - $f->getMTime()) / 86400);
        $orphans[] = array(
            'path' => $rel,
            'size' => $size,
            'age_days' => $age,
            'level' => ezweb_cl_risk($rel, $ext, $size, $age),
        );
    }
    usort($orphans, function ($a, $b) {
        return $b['size'] <=> $a['size'];
    });
    return array($base, $orphans, array(
        'total_files' => $total_files,
        'total_size' => $total_size,
        'skipped_files' => $skipped,
    ));
}

function ezweb_cl_scan_media() {
    list($base, $orphans, $totals) = ezweb_cl_find_orphans();
    if ($base === null) {
        return array('error' => $orphans);
    }
    $levels = array();
    foreach (array('safe', 'low', 'medium', 'high') as $l) {
        $levels[$l] = array('count' => 0, 'size' => 0);
    }
    foreach ($orphans as $o) {
        $levels[$o['level']]['count']++;
        $levels[$o['level']]['size'] += $o['size'];
    }
    return array_merge($totals, array(
        'orphan_count' => count($orphans),
        'orphan_size' => array_sum(array_column($orphans, 'size')),
        'levels' => $levels,
        'files' => array_slice($orphans, 0, 500),
    ));
}

/**
 * params: {"levels": [...], "paths": [...]} — deletes the orphans of the
 * given risk levels plus the listed paths, each only if the fresh scan
 * still reports it as an orphan.
 */
function ezweb_cl_do_media($params) {
    list($base, $orphans) = ezweb_cl_find_orphans();
    if ($base === null) {
        return array('error' => $orphans);
    }
    $levels = array_flip(array_intersect((array) ($params['levels'] ?? array()), array('safe', 'low', 'medium', 'high')));
    $paths = array_flip(array_filter((array) ($params['paths'] ?? array()), 'is_string'));
    $real_base = realpath($base);
    $deleted = 0;
    $size = 0;
    $failed = array();
    foreach ($orphans as $o) {
        if (!isset($levels[$o['level']]) && !isset($paths[$o['path']])) {
            continue;
        }
        $full = $base . '/' . $o['path'];
        $real = realpath($full);
        if ($real === false || strpos($real, $real_base . '/') !== 0 || is_link($full)) {
            $failed[] = $o['path'];
            continue;
        }
        if (@unlink($full)) {
            $deleted++;
            $size += $o['size'];
        } else {
            $failed[] = $o['path'];
        }
    }
    return array('deleted' => $deleted, 'size' => $size, 'failed' => array_slice($failed, 0, 50), 'failed_count' => count($failed));
}

// ── Invalid plugin / theme folders ──────────────────────────────────────────

function ezweb_cl_invalid_plugin_dirs() {
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    wp_cache_delete('plugins', 'plugins');
    $valid = array();
    foreach (array_keys(get_plugins()) as $file) {
        if (strpos($file, '/') !== false) {
            $valid[strtok($file, '/')] = true;
        }
    }
    $out = array();
    foreach ((array) @scandir(WP_PLUGIN_DIR) as $name) {
        if (isset($valid[$name]) || !ezweb_cl_is_direct_child(WP_PLUGIN_DIR, $name)) {
            continue;
        }
        $out[] = $name;
    }
    return $out;
}

function ezweb_cl_invalid_theme_dirs() {
    $root = get_theme_root();
    $keep = array(get_stylesheet() => true, get_template() => true);
    $out = array();
    foreach ((array) @scandir($root) as $name) {
        if (isset($keep[$name]) || !ezweb_cl_is_direct_child($root, $name)) {
            continue;
        }
        $style = $root . '/' . $name . '/style.css';
        if (is_file($style)) {
            $h = get_file_data($style, array('name' => 'Theme Name'));
            if (!empty($h['name'])) {
                continue;
            }
        }
        $out[] = $name;
    }
    return $out;
}

function ezweb_cl_scan_folders() {
    $describe = function ($base, $names) {
        $rows = array();
        foreach ($names as $n) {
            list($size, $files) = ezweb_cl_dir_size($base . '/' . $n);
            $rows[] = array('name' => $n, 'size' => $size, 'files' => $files);
        }
        usort($rows, function ($a, $b) {
            return $b['size'] <=> $a['size'];
        });
        return $rows;
    };
    return array(
        'plugins' => $describe(WP_PLUGIN_DIR, ezweb_cl_invalid_plugin_dirs()),
        'themes' => $describe(get_theme_root(), ezweb_cl_invalid_theme_dirs()),
    );
}

/** params: {"plugins": [...], "themes": [...]} */
function ezweb_cl_do_folders($params) {
    $deleted = array();
    $failed = array();
    $jobs = array(
        array(WP_PLUGIN_DIR, ezweb_cl_invalid_plugin_dirs(), (array) ($params['plugins'] ?? array())),
        array(get_theme_root(), ezweb_cl_invalid_theme_dirs(), (array) ($params['themes'] ?? array())),
    );
    foreach ($jobs as $job) {
        list($base, $invalid, $wanted) = $job;
        foreach (array_intersect($wanted, $invalid) as $name) {
            if (!ezweb_cl_is_direct_child($base, $name)) {
                $failed[] = $name;
                continue;
            }
            ezweb_cl_rmtree($base . '/' . $name);
            if (file_exists($base . '/' . $name)) {
                $failed[] = $name;
            } else {
                $deleted[] = $name;
            }
        }
    }
    return array('deleted' => $deleted, 'failed' => $failed);
}

// ── Leftover tables ─────────────────────────────────────────────────────────
// Only facts are gathered here; app/sites/cleanup.py decides which tables
// belong to a plugin that is no longer installed.

function ezweb_cl_core_tables() {
    global $wpdb;
    return array_values($wpdb->tables('all', true));
}

function ezweb_cl_scan_tables() {
    global $wpdb;
    if (is_multisite()) {
        return array('error' => '多站台（multisite）安裝不支援殘留資料表掃描。');
    }
    if (!function_exists('get_plugins')) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $installed = array();
    foreach (array_keys(get_plugins()) as $file) {
        $installed[strtolower(strpos($file, '/') !== false ? strtok($file, '/') : basename($file, '.php'))] = true;
    }
    foreach (array_keys(get_mu_plugins()) as $file) {
        $installed[strtolower(basename($file, '.php'))] = true;
    }
    foreach ((array) @scandir(WPMU_PLUGIN_DIR) as $name) {
        if ($name !== '' && $name[0] !== '.' && is_dir(WPMU_PLUGIN_DIR . '/' . $name)) {
            $installed[strtolower($name)] = true;
        }
    }
    $rows = $wpdb->get_results($wpdb->prepare(
        "SELECT TABLE_NAME AS name, DATA_LENGTH + INDEX_LENGTH AS size, TABLE_ROWS AS row_count
         FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s AND TABLE_NAME LIKE %s",
        DB_NAME, $wpdb->esc_like($wpdb->prefix) . '%'
    ), ARRAY_A);
    $core = array_flip(ezweb_cl_core_tables());
    $tables = array();
    foreach ((array) $rows as $r) {
        if (isset($core[$r['name']])) {
            continue;
        }
        $tables[] = array(
            'name' => $r['name'],
            'short' => substr($r['name'], strlen($wpdb->prefix)),
            'size' => (int) $r['size'],
            'rows' => (int) $r['row_count'],
        );
    }
    return array(
        'prefix' => $wpdb->prefix,
        'installed_plugins' => array_keys($installed),
        'tables' => $tables,
    );
}

/** params: {"tables": [...]} — full table names, already vetted by cleanup.py. */
function ezweb_cl_do_tables($params) {
    global $wpdb;
    if (is_multisite()) {
        return array('error' => '多站台（multisite）安裝不支援刪除資料表。');
    }
    $existing = array_flip((array) $wpdb->get_col($wpdb->prepare(
        "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = %s", DB_NAME
    )));
    $core = array_flip(ezweb_cl_core_tables());
    $dropped = array();
    $failed = array();
    foreach ((array) ($params['tables'] ?? array()) as $t) {
        if (!is_string($t) || !preg_match('/^[A-Za-z0-9_$]+$/', $t) || strpos($t, $wpdb->prefix) !== 0
            || isset($core[$t]) || !isset($existing[$t])) {
            $failed[] = (string) $t;
            continue;
        }
        if ($wpdb->query("DROP TABLE `$t`") !== false) {
            $dropped[] = $t;
        } else {
            $failed[] = $t;
        }
    }
    return array('dropped' => $dropped, 'failed' => $failed);
}

// ── Autoloaded options ──────────────────────────────────────────────────────
// Facts only; classification lives in app/sites/cleanup.py.

function ezweb_cl_autoload_values() {
    return "('yes','on','auto','auto-on')";
}

function ezweb_cl_scan_autoload() {
    global $wpdb;
    $in = ezweb_cl_autoload_values();
    $options = $wpdb->get_results(
        "SELECT option_name AS name, LENGTH(option_value) AS size FROM {$wpdb->options} WHERE autoload IN $in",
        ARRAY_A
    );
    return array(
        'stylesheet' => get_stylesheet(),
        'template' => get_template(),
        'active_plugins' => array_values((array) get_option('active_plugins', array())),
        'options' => array_map(function ($o) {
            return array('name' => $o['name'], 'size' => (int) $o['size']);
        }, (array) $options),
    );
}

/** params: {"names": [...]} — turns autoload off; the options stay. */
function ezweb_cl_do_autoload($params) {
    global $wpdb;
    $names = array_values(array_filter((array) ($params['names'] ?? array()), 'is_string'));
    if (!$names) {
        return array('changed' => 0);
    }
    $in = ezweb_cl_autoload_values();
    $verified = array();
    foreach (array_chunk($names, 500) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '%s'));
        $verified = array_merge($verified, (array) $wpdb->get_col($wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE autoload IN $in AND option_name IN ($ph)",
            $chunk
        )));
    }
    if (!$verified) {
        return array('changed' => 0);
    }
    if (function_exists('wp_set_option_autoload_values')) {
        wp_set_option_autoload_values(array_fill_keys($verified, false));
    } else {
        foreach (array_chunk($verified, 500) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '%s'));
            $wpdb->query($wpdb->prepare(
                "UPDATE {$wpdb->options} SET autoload = 'no' WHERE option_name IN ($ph)", $chunk
            ));
        }
        wp_cache_delete('alloptions', 'options');
    }
    return array('changed' => count($verified));
}

// ── Main ────────────────────────────────────────────────────────────────────

$ezweb_cl_actions = array(
    'db' => 'ezweb_cl_do_db',
    'media' => 'ezweb_cl_do_media',
    'folders' => 'ezweb_cl_do_folders',
    'tables' => 'ezweb_cl_do_tables',
    'autoload' => 'ezweb_cl_do_autoload',
);
$ezweb_cl_scans = array(
    'db' => 'ezweb_cl_scan_db',
    'media' => 'ezweb_cl_scan_media',
    'folders' => 'ezweb_cl_scan_folders',
    'tables' => 'ezweb_cl_scan_tables',
    'autoload' => 'ezweb_cl_scan_autoload',
);

$ezweb_cl_out = array('action' => null, 'report' => array());
$ezweb_cl_action = $ezweb_cl_args['action'] ?? null;
if ($ezweb_cl_action !== null) {
    if (!isset($ezweb_cl_actions[$ezweb_cl_action])) {
        $ezweb_cl_out['action'] = array('error' => 'unknown action');
    } else {
        $ezweb_cl_out['action'] = call_user_func($ezweb_cl_actions[$ezweb_cl_action], (array) ($ezweb_cl_args['params'] ?? array()));
    }
}
foreach ((array) ($ezweb_cl_args['sections'] ?? array()) as $ezweb_cl_s) {
    if (isset($ezweb_cl_scans[$ezweb_cl_s])) {
        $ezweb_cl_out['report'][$ezweb_cl_s] = call_user_func($ezweb_cl_scans[$ezweb_cl_s]);
    }
}
echo "\nEZWEB_CLEANUP_JSON:" . wp_json_encode($ezweb_cl_out) . "\n";
