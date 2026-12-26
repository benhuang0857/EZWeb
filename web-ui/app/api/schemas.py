from pydantic import BaseModel


class SiteCreate(BaseModel):
    display_name: str
    template_id: str
    wp_title: str
    wp_admin_user: str
    wp_admin_pass: str
    wp_admin_email: str
    domain_develop: str | None = None
    domain_qa: str | None = None
    domain_prod: str | None = None
    stage: str = "develop"
    wp_port: int | None = None
    pma_port: int | None = None


class StageUpdate(BaseModel):
    stage: str


class DomainsUpdate(BaseModel):
    domain_develop: str | None = None
    domain_qa: str | None = None
    domain_prod: str | None = None


class WpCliCommand(BaseModel):
    args: list[str]


class CleanupExecuteRequest(BaseModel):
    # None = revisions, auto_drafts, spam_comments, expired_transients. The
    # trash categories (trash_posts, trash_comments) must be named. See
    # app/sites/cleanup.py::DB_CATEGORIES.
    categories: list[str] | None = None


class CleanupMediaRequest(BaseModel):
    # Risk levels (safe / low / medium / high) and/or paths relative to
    # wp-content/uploads, as reported by GET /cleanup/report.
    levels: list[str] = []
    paths: list[str] = []


class CleanupFoldersRequest(BaseModel):
    plugins: list[str] = []
    themes: list[str] = []


class CleanupTablesRequest(BaseModel):
    tables: list[str]


class CleanupAutoloadRequest(BaseModel):
    categories: list[str]


class BackupSchedule(BaseModel):
    # off / daily / weekly. hour = hour of day (0-23, server local time).
    # keep = how many automatic backups to retain.
    schedule: str
    hour: int = 3
    keep: int = 5
