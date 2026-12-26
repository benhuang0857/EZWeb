"""
Site junk cleanup: database junk, orphan media files, invalid plugin/theme
folders, leftover plugin tables and needlessly autoloaded options.

All of it runs as one server-owned PHP script (cleanup_probe.php) inside
the site's wpcli container, so a scan of every section boots WordPress only
once. Like the rest of app/sites, the caller never supplies code, SQL or a
path: actions take names that a scan reported, and both this module and the
PHP side re-check them against a fresh scan before touching anything.

Leftover tables and autoload options are classified here rather than in
PHP: the rules are data (which plugin owns which tables, which options are
safe to stop autoloading) and are easier to read and adjust in Python.
"""
import base64
import json
from pathlib import Path

from sqlalchemy.orm import Session

from app.models import Site
from app.sites import docker_runner
from app.sites.service import _log

SECTIONS = ("db", "media", "folders", "tables", "autoload")

_PROBE_PATH = Path(__file__).with_name("cleanup_probe.php")
_MARKER = "EZWEB_CLEANUP_JSON:"
_ARGS_SLOT = "base64_decode('EZWEB_ARGS')"  # the one place the probe reads its input
# A media scan walks every file in uploads; deleting thousands of revisions
# calls wp_delete_post() for each. Both can take minutes on a big site.
_TIMEOUT_SEC = 1800


# ── Database junk ────────────────────────────────────────────────────────────

DB_CATEGORIES = {
    "revisions": ("文章修訂版本", "每次儲存文章時留下的歷史版本。"),
    "auto_drafts": ("自動儲存草稿", "編輯器自動建立、沒有被發佈的草稿。"),
    "trash_posts": ("垃圾桶文章", "已移到垃圾桶的文章與頁面，清除後無法再還原。"),
    "spam_comments": ("垃圾留言", "被標記為垃圾的留言。"),
    "trash_comments": ("垃圾桶留言", "已移到垃圾桶的留言，清除後無法再還原。"),
    "expired_transients": ("過期暫存資料", "已過期、不會再被使用的快取資料。"),
}
# What "clean everything" means when an API caller names no categories.
# The trash categories are left out: emptying a trash can't be undone, so
# it must be asked for by name.
DEFAULT_DB_CATEGORIES = ("revisions", "auto_drafts", "spam_comments", "expired_transients")


# ── Leftover tables ──────────────────────────────────────────────────────────
# (table name prefix after the site's own prefix, plugin, plugin slugs).
# A table matching a prefix is reported only when none of the slugs is
# installed (active or not, including must-use). Tables that match no entry
# are never reported: without knowing the owner there is no way to tell a
# leftover from a table something still uses. Action Scheduler tables are
# deliberately absent — it is bundled inside many plugins.
_TABLE_OWNERS: tuple[tuple[str, str, tuple[str, ...]], ...] = (
    ("wc_", "WooCommerce", ("woocommerce",)),
    ("woocommerce_", "WooCommerce", ("woocommerce",)),
    ("yoast_", "Yoast SEO", ("wordpress-seo", "wordpress-seo-premium")),
    ("aioseo_", "All in One SEO", ("all-in-one-seo-pack", "all-in-one-seo-pack-pro")),
    ("rank_math", "Rank Math", ("seo-by-rank-math", "seo-by-rank-math-pro")),
    ("e_events", "Elementor", ("elementor", "elementor-pro")),
    ("e_submissions", "Elementor Pro", ("elementor-pro",)),
    ("e_notes", "Elementor Pro", ("elementor-pro",)),
    ("wpforms_", "WPForms", ("wpforms-lite", "wpforms")),
    ("redirection_", "Redirection", ("redirection",)),
    ("wfls_", "Wordfence", ("wordfence",)),
    ("wf", "Wordfence", ("wordfence",)),
    ("icl_", "WPML", ("sitepress-multilingual-cms",)),
    ("wpml_", "WPML", ("sitepress-multilingual-cms",)),
    ("litespeed_", "LiteSpeed Cache", ("litespeed-cache",)),
    ("wpmailsmtp_", "WP Mail SMTP", ("wp-mail-smtp", "wp-mail-smtp-pro")),
    ("gf_", "Gravity Forms", ("gravityforms",)),
    ("rg_", "Gravity Forms", ("gravityforms",)),
    ("frm_", "Formidable Forms", ("formidable", "formidable-pro")),
    ("ewwwio_", "EWWW Image Optimizer", ("ewww-image-optimizer",)),
    ("nf3_", "Ninja Forms", ("ninja-forms",)),
    ("wpr_", "WP Rocket", ("wp-rocket",)),
    ("aiowps_", "All-In-One Security", ("all-in-one-wp-security-and-firewall",)),
    ("itsec_", "Solid Security", ("better-wp-security", "ithemes-security-pro")),
    ("mailpoet_", "MailPoet", ("mailpoet", "mailpoet-premium")),
    ("wsal_", "WP Activity Log", ("wp-security-audit-log", "wp-security-audit-log-premium")),
    ("pmxi_", "WP All Import", ("wp-all-import", "wp-all-import-pro")),
    ("pmxe_", "WP All Export", ("wp-all-export", "wp-all-export-pro")),
    ("statistics_", "WP Statistics", ("wp-statistics",)),
    ("cky_", "CookieYes", ("cookie-law-info",)),
    ("duplicator_", "Duplicator", ("duplicator", "duplicator-pro")),
    ("db7_forms", "Contact Form CFDB7", ("contact-form-cfdb7",)),
    ("cf7dbplugin_", "Contact Form DB", ("contact-form-7-to-database-extension",)),
    ("revslider_", "Slider Revolution", ("revslider",)),
    ("layerslider", "LayerSlider", ("layerslider",)),
    ("ppress_", "ProfilePress", ("wp-user-avatar",)),
    ("snippets", "Code Snippets", ("code-snippets", "code-snippets-pro")),
    ("trp_", "TranslatePress", ("translatepress-multilingual",)),
    ("pmpro_", "Paid Memberships Pro", ("paid-memberships-pro",)),
    ("hustle_", "Hustle", ("wordpress-popup",)),
    ("jetpack_", "Jetpack", ("jetpack",)),
)


def _classify_tables(data: dict) -> dict:
    if data.get("error"):
        return {"error": data["error"]}
    installed = {s.lower() for s in data.get("installed_plugins", [])}
    orphans = []
    for t in data.get("tables", []):
        short = t["short"].lower()
        owner = next((o for o in _TABLE_OWNERS if short.startswith(o[0])), None)
        if owner and not any(slug in installed for slug in owner[2]):
            orphans.append({**t, "plugin": owner[1]})
    orphans.sort(key=lambda t: -t["size"])
    return {"tables": orphans, "total_size": sum(t["size"] for t in orphans)}


# ── Autoloaded options ───────────────────────────────────────────────────────
# Turning autoload off never breaks anything: WordPress still reads such an
# option when asked for it, just with its own query instead of up front on
# every page load. "safe" options belong to inactive plugins/themes or are
# one-off flags and caches; "review" ones may be read on every page.

_SAFE, _REVIEW = "safe", "review"

_PREFIX_RULES = (  # longest prefixes of a group first
    ("_site_transient_", "transient", _SAFE, "暫存快取（transients）"),
    ("_transient_", "transient", _SAFE, "暫存快取（transients）"),
    ("_adminify_", "adminify", _SAFE, "Adminify 後台設定"),
    ("_wpadminify", "adminify", _SAFE, "Adminify 後台設定"),
    ("wp_adminify_", "adminify", _SAFE, "Adminify 後台設定"),
    ("adminify_", "adminify", _SAFE, "Adminify 後台設定"),
    ("elementor_experiment-", "elementor_exp", _SAFE, "Elementor 實驗功能"),
    ("elementor_raven_", "elementor_raven", _SAFE, "Elementor Raven 元件"),
    ("wpmf_", "wpmf", _SAFE, "WP Media Folder"),
    ("_wpmf_", "wpmf", _SAFE, "WP Media Folder"),
    ("udb_", "udb", _SAFE, "Ultimate Dashboard"),
    ("ultimate_dashboard", "udb", _SAFE, "Ultimate Dashboard"),
    ("wpforms_", "wpforms", _REVIEW, "WPForms"),
    ("jetpack_", "jetpack", _SAFE, "Jetpack 殘留"),
    ("scm_", "scm", _SAFE, "Server Cache Manager"),
    ("wp-reset", "wp_reset", _SAFE, "WP Reset"),
    ("woocommerce_myaccount_", "woo_endpoint", _SAFE, "WooCommerce 端點"),
    ("woocommerce_task_list_", "woo_admin", _SAFE, "WooCommerce 後台"),
)

_SUFFIX_RULES = (
    ("_children", "folder_cache", _REVIEW, "分類階層快取"),
)

_ELEMENTOR_SAFE = (
    "_elementor_installed_time", "_elementor_pro_installed_time",
    "_elementor_pro_api_requests_lock", "_elementor_settings_update_time",
    "elementor_allow_tracking", "elementor_tracker_last_send", "elementor_tracker_notice",
    "elementor_pro_tracker_notice", "elementor_onboarded",
    "elementor_install_history", "elementor_pro_install_history",
    "elementor_connect_site_key", "elementor_editor_break_lines",
    "elementor_exclude_user_roles", "elementor_role-manager",
    "elementor_scheme_color", "elementor_scheme_color-picker", "elementor_scheme_typography",
    "elementor_pro_activecampaign_api_key", "elementor_pro_activecampaign_api_url",
    "elementor_pro_convertkit_api_key", "elementor_pro_drip_api_token",
    "elementor_pro_facebook_app_id", "elementor_pro_getresponse_api_key",
    "elementor_pro_mailchimp_api_key", "elementor_pro_mailerlite_api_key",
    "elementor_pro_stripe_live_secret_key", "elementor_pro_stripe_test_secret_key",
    "elementor_sellkit_stripe_live_secret_key", "elementor_sellkit_stripe_test_secret_key",
    "elementor_stripe_legal_disclaimer", "elementor_typekit-kit-id",
    "elementor_validate_stripe_api_live_secret_key_button",
    "elementor_validate_stripe_api_test_secret_key_button",
    "elementor_reset_presets_data",
)
_ELEMENTOR_REVIEW = (
    "elementor_pro_recaptcha_secret_key", "elementor_pro_recaptcha_site_key",
    "elementor_pro_recaptcha_v3_secret_key", "elementor_pro_recaptcha_v3_site_key",
    "elementor_pro_recaptcha_v3_threshold",
)
_WOO_SAFE = (
    "woocommerce_admin_install_timestamp", "woocommerce_admin_notices",
    "woocommerce_analytics_enabled", "woocommerce_api_enabled",
    "woocommerce_attribute_lookup_direct_updates",
    "woocommerce_custom_orders_table_created", "woocommerce_custom_orders_table_data_sync_enabled",
    "woocommerce_default_homepage_layout",
    "woocommerce_downloads_add_hash_to_filename",
    "woocommerce_feature_order_attribution_enabled",
    "woocommerce_feature_product_block_editor_enabled",
    "woocommerce_inbox_variant_assignment",
    "woocommerce_maxmind_geolocation_settings", "woocommerce_maybe_regenerate_images_hash",
    "woocommerce_navigation_enabled", "woocommerce_new_product_management_enabled",
    "woocommerce_newly_installed", "woocommerce_onboarding_profile",
    "woocommerce_paypal_settings", "woocommerce_product_match_featured_image_by_sku",
    "woocommerce_queue_flush_rewrite_rules", "woocommerce_remote_variant_assignment",
    "woocommerce_schema_version", "woocommerce_shipping_debug_mode",
    "wcpay_was_in_use", "woocommerce_refund_returns_page_id",
    "woocommerce_checkout_privacy_policy_text",
    "woocommerce_registration_privacy_policy_text",
)
_MISC_SAFE = (
    "acf_version", "action_scheduler_hybrid_store_demarkation",
    "action_scheduler_lock_async-request-runner",
    "schema-ActionScheduler_LoggerSchema", "schema-ActionScheduler_StoreSchema",
    "ai1wm_updater", "cptui_new_install", "dashboard_widgets",
    "finished_splitting_shared_terms", "finished_updating_comment_type",
    "hfcm_activation_date", "loco_settings", "pll_dismissed_notices",
    "rank_math_content_ai_viewed", "rank_math_install_date", "rank_math_is_configured",
    "rank_math_notifications", "rank_math_registration_skip",
    "rank_math_review_posts_converted", "rank_math_wizard_completed",
    "recovery_mode_email_last_sent", "review_notice_dismissed",
    "sellkit-installed-time", "sellkit_dismiss_license_notice",
    "wf_plugin_act_error", "wp_calendar_block_has_published_posts",
    "wp_db_backup_backups", "wp_db_backup_options",
)
_EXACT_RULES: dict[str, tuple[str, str, str]] = {
    **{n: ("elementor_api", _SAFE, "Elementor 授權與追蹤") for n in _ELEMENTOR_SAFE},
    **{n: ("elementor_recaptcha", _REVIEW, "Elementor reCAPTCHA 設定") for n in _ELEMENTOR_REVIEW},
    **{n: ("woo_backend", _SAFE, "WooCommerce 後台旗標") for n in _WOO_SAFE},
    **{n: ("misc", _SAFE, "其他一次性旗標") for n in _MISC_SAFE},
}
# Options of a theme, only junk while that theme is not in use.
_THEME_RULES = (
    (("jupiterx", "jupiterx-posts-with-conditions", "jupiterx_custom_icon_sets_config",
      "jupiterx_customizer_polylang_settings_zh", "jx_my_account_custom_tab",
      "widget_jupiterx_posts", "widget_jupiterx_social"), "jupiterx"),
    (("astra-settings", "astra_docs_data"), "astra"),
    (("generate_db_version", "generate_dynamic_css_cached_version", "generate_dynamic_css_output"), "generatepress"),
    (("hello_theme_version",), "hello-elementor"),
    (("dismissed-oceanwp_plugin_notice",), "oceanwp"),
    (("widget_presscore-accordion-widget", "widget_presscore-blog-categories",
      "widget_presscore-blog-posts", "widget_presscore-contact-form-widget",
      "widget_presscore-contact-info-widget", "widget_presscore-custom-menu-one",
      "widget_presscore-custom-menu-two", "widget_presscore-portfolio",
      "widget_presscore-progress-bars-widget"), "dt-the7"),
)
_YOAST_OPTIONS = ("wpseo", "wpseo_social", "wpseo_taxonomy_meta", "wpseo_titles", "yoast_migrations_free")


def _classify_option(name: str, themes: tuple[str, str], active_plugins: list[str]) -> tuple[str, str, str] | None:
    """(category, level, label), or None to leave the option alone."""
    if name in _EXACT_RULES:
        return _EXACT_RULES[name]
    for names, theme in _THEME_RULES:
        if name in names:
            if any(theme in t for t in themes):
                return None
            return ("inactive_theme", _SAFE, "未使用中佈景主題的設定")
    if name in _YOAST_OPTIONS:
        if any(p.startswith("wordpress-seo") for p in active_plugins):
            return None
        return ("yoast_inactive", _SAFE, "Yoast SEO 殘留")
    for prefix, cat, level, label in _PREFIX_RULES:
        if name.startswith(prefix):
            return (cat, level, label)
    for suffix, cat, level, label in _SUFFIX_RULES:
        if name.endswith(suffix):
            return (cat, level, label)
    return None


def _classify_autoload(data: dict) -> dict:
    themes = (data.get("stylesheet") or "", data.get("template") or "")
    active = [p.lower() for p in data.get("active_plugins", []) if isinstance(p, str)]
    options = data.get("options", [])
    cats: dict[str, dict] = {}
    for o in options:
        c = _classify_option(o["name"], themes, active)
        if c is None:
            continue
        key, level, label = c
        cat = cats.setdefault(key, {"key": key, "label": label, "level": level, "count": 0, "size": 0, "names": []})
        cat["count"] += 1
        cat["size"] += o["size"]
        cat["names"].append(o["name"])
    ordered = sorted(cats.values(), key=lambda c: (c["level"] != _SAFE, -c["size"]))
    return {
        "count": len(options),
        "size": sum(o["size"] for o in options),
        "categories": ordered,
    }


# ── Running the probe ────────────────────────────────────────────────────────

def _parse(out: str) -> dict | None:
    if _MARKER not in out:
        return None
    try:
        return json.loads(out.rsplit(_MARKER, 1)[1].strip().splitlines()[0])
    except (ValueError, IndexError):
        return None


async def _run(
    site: Site, action: str | None, params: dict | None, sections, load_plugins: bool
) -> tuple[dict, str]:
    """Returns (parsed output, raw stdout+stderr for the log). Raises
    ValueError if the site isn't running, RuntimeError if the script
    failed."""
    if site.status != "running":
        raise ValueError(f"站台目前狀態為 {site.status}，無法執行清理")
    args = {"action": action, "params": params or {}, "sections": list(sections)}
    encoded = base64.b64encode(json.dumps(args).encode()).decode()
    php = _PROBE_PATH.read_text(encoding="utf-8")
    if php.count(_ARGS_SLOT) != 1:
        raise RuntimeError("cleanup_probe.php 的參數位置不正確")
    php = php.replace(_ARGS_SLOT, f"base64_decode('{encoded}')")
    # Scans and file/table operations only read the database and the
    # filesystem, so plugins and the theme aren't loaded: faster, and a
    # broken plugin can't stop the cleanup. Deleting posts and comments does
    # load them, so plugins can remove their own data that hangs off a post.
    wp_args = [] if load_plugins else ["--skip-plugins", "--skip-themes"]
    rc, out, err = await docker_runner.wp_eval_stdin(Path(site.site_path), php, *wp_args, timeout=_TIMEOUT_SEC)
    data = _parse(out)
    if rc != 0 or data is None:
        detail = (err or out).strip()[-500:] or "沒有輸出"
        raise RuntimeError(f"清理程式執行失敗：\n{detail}")
    return data, (err or "").strip()


def _finish_report(raw: dict) -> dict:
    report = dict(raw)
    if "db" in report:
        report["db"] = [
            {"key": k, "label": label, "description": desc, "count": int(report["db"].get(k, 0))}
            for k, (label, desc) in DB_CATEGORIES.items()
        ]
    if "tables" in report:
        report["tables"] = _classify_tables(report["tables"])
    if "autoload" in report:
        report["autoload"] = _classify_autoload(report["autoload"])
    return report


async def scan(site: Site, sections=SECTIONS) -> dict:
    """Read-only. Keys of the result are the requested sections."""
    data, _ = await _run(site, None, None, sections, load_plugins=False)
    return _finish_report(data["report"])


async def _act(
    db: Session, site: Site, user_id: int | None, op: str, action: str, params: dict,
    rescan, load_plugins: bool = False,
) -> tuple[dict, dict | None]:
    data, err = await _run(site, action, params, rescan, load_plugins)
    result = data.get("action") or {}
    rc = 1 if result.get("error") else 0
    _log(db, site.id, user_id, op, rc, json.dumps({"params": params, "result": result}, ensure_ascii=False), err)
    if result.get("error"):
        raise ValueError(result["error"])
    return result, (_finish_report(data["report"]) if rescan else None)


# ── Actions ──────────────────────────────────────────────────────────────────
# Each returns (result, report). report is a fresh scan of `rescan` (None if
# empty), done in the same WordPress boot as the action.

async def clean_db(db: Session, site: Site, user_id: int | None, categories, rescan=()) -> tuple[dict, dict | None]:
    categories = list(dict.fromkeys(categories or DEFAULT_DB_CATEGORIES))
    unknown = set(categories) - set(DB_CATEGORIES)
    if unknown:
        raise ValueError(f"未知的清理類別：{', '.join(sorted(unknown))}")
    result, report = await _act(
        db, site, user_id, "cleanup-db", "db", {"categories": categories}, rescan, load_plugins=True
    )
    return {k: int(v) for k, v in (result.get("deleted") or {}).items()}, report


_MEDIA_LEVELS = ("safe", "low", "medium", "high")
_MAX_PATHS = 1000


async def delete_media(
    db: Session, site: Site, user_id: int | None, levels=(), paths=(), rescan=()
) -> tuple[dict, dict | None]:
    """Deletes orphan files of the given risk levels and/or the given paths
    (relative to uploads). Only files the fresh scan still reports as
    orphans are deleted."""
    levels = [lv for lv in dict.fromkeys(levels or ()) if lv in _MEDIA_LEVELS]
    paths = [p for p in dict.fromkeys(paths or ()) if isinstance(p, str) and p]
    if not levels and not paths:
        raise ValueError("請選擇要刪除的檔案或風險等級")
    if len(paths) > _MAX_PATHS:
        raise ValueError(f"一次最多刪除 {_MAX_PATHS} 個指定檔案")
    return await _act(db, site, user_id, "cleanup-media", "media", {"levels": levels, "paths": paths}, rescan)


async def delete_folders(
    db: Session, site: Site, user_id: int | None, plugins=(), themes=(), rescan=()
) -> tuple[dict, dict | None]:
    """Deletes plugin/theme directories that WordPress doesn't recognise as
    a plugin/theme. The active theme and its parent are never deleted."""
    plugins = [p for p in dict.fromkeys(plugins or ()) if isinstance(p, str) and p]
    themes = [t for t in dict.fromkeys(themes or ()) if isinstance(t, str) and t]
    if not plugins and not themes:
        raise ValueError("請選擇要刪除的資料夾")
    return await _act(db, site, user_id, "cleanup-folders", "folders", {"plugins": plugins, "themes": themes}, rescan)


async def drop_tables(
    db: Session, site: Site, user_id: int | None, tables, rescan=()
) -> tuple[dict, dict | None]:
    """Drops leftover tables. Only names the current scan classifies as
    leftovers are passed on; anything else is reported as skipped."""
    wanted = [t for t in dict.fromkeys(tables or ()) if isinstance(t, str) and t]
    if not wanted:
        raise ValueError("請選擇要刪除的資料表")
    current = (await scan(site, ("tables",)))["tables"]
    if current.get("error"):
        raise ValueError(current["error"])
    allowed = {t["name"] for t in current["tables"]}
    vetted = [t for t in wanted if t in allowed]
    skipped = [t for t in wanted if t not in allowed]
    if not vetted:
        raise ValueError("選擇的資料表都不是殘留資料表（可能已刪除，或對應的外掛已重新安裝）")
    result, report = await _act(db, site, user_id, "cleanup-tables", "tables", {"tables": vetted}, rescan)
    result["failed"] = list(result.get("failed") or []) + skipped
    return result, report


async def disable_autoload(
    db: Session, site: Site, user_id: int | None, categories, rescan=()
) -> tuple[dict, dict | None]:
    """Turns autoload off for every option in the given categories (keys of
    the scan's autoload.categories). The options themselves are kept."""
    wanted = set(categories or ())
    if not wanted:
        raise ValueError("請選擇要關閉自動載入的分類")
    current = (await scan(site, ("autoload",)))["autoload"]
    names = [n for c in current["categories"] if c["key"] in wanted for n in c["names"]]
    if not names:
        raise ValueError("選擇的分類目前沒有可處理的選項")
    return await _act(db, site, user_id, "cleanup-autoload", "autoload", {"names": names}, rescan)
