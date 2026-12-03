<?php

use App\Support\DiscordDestinationProvider;
use App\Support\RecordingDestinationProvider;
use App\Support\RedditSourceProvider;
use App\Support\RssSourceProvider;
use App\Support\TelegramDestinationProvider;
use App\Support\TwitterSourceProvider;
use App\Support\WebhookDestinationProvider;
use App\Support\WebPageSourceProvider;
use App\Support\YouTubeSourceProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Parent Brand
    |--------------------------------------------------------------------------
    |
    | The product name and public URL come from "app.name" and "app.url", so
    | APP_NAME and APP_URL stay the single source for both. This value names
    | the brand the product is published under.
    |
    */

    'brand' => env('BRAND_NAME', 'Michimono'),

    /*
    |--------------------------------------------------------------------------
    | Support Contact
    |--------------------------------------------------------------------------
    |
    | The address users are pointed at for help. It follows the deployed
    | domain, so it is read from the environment rather than written into
    | views or mail templates.
    |
    */

    'support_email' => env('SUPPORT_EMAIL', 'support@michicast.com'),

    /*
    |--------------------------------------------------------------------------
    | Documentation
    |--------------------------------------------------------------------------
    |
    | Where the product's public documentation starts. The landing page links
    | to it once DOCUMENTATION_URL is set, and shows no documentation link
    | while it is empty.
    |
    */

    'documentation_url' => env('DOCUMENTATION_URL'),

    /*
    |--------------------------------------------------------------------------
    | Platform Admins
    |--------------------------------------------------------------------------
    |
    | Comma-separated emails of users who operate the platform. Matched
    | case-insensitively after trim. There is no database flag and no
    | Artisan promotion command: change PLATFORM_ADMIN_EMAILS and recreate
    | the app container. Empty or missing denies everyone.
    |
    */

    'platform_admin_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('PLATFORM_ADMIN_EMAILS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Platform Admin Area
    |--------------------------------------------------------------------------
    |
    | Optional IP allowlist for /admin (comma-separated; CIDR allowed). Empty
    | means no IP restriction. Password confirmation for the admin group
    | expires sooner than the app-wide auth.password_timeout.
    |
    */

    'admin' => [
        'allowed_ips' => array_values(array_filter(array_map(
            static fn (string $ip): string => trim($ip),
            explode(',', (string) env('ADMIN_ALLOWED_IPS', '')),
        ))),
        'password_timeout' => (int) env('ADMIN_PASSWORD_TIMEOUT', 900),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queued Project Runs
    |--------------------------------------------------------------------------
    |
    | When true, projects:dispatch and Run now hand claimed projects to the
    | RunProject job on the default queue, and Send latest uses SendLatestJob.
    | The droplet sets this true. The hand-installed cron host can leave it
    | false so runs stay inline without a long-lived worker.
    |
    */

    'runs_on_queue' => filter_var(env('MICHICAST_RUNS_ON_QUEUE', false), FILTER_VALIDATE_BOOL),

    /*
    |--------------------------------------------------------------------------
    | Registration
    |--------------------------------------------------------------------------
    |
    | Who may create an account: "open", "invite_only" (only emails with a
    | pending, unexpired invitation) or "closed". The optional daily cap
    | closes registration once that many accounts were created since
    | midnight UTC. Both are defaults: an admin can change them at
    | /admin/settings, which stores rows in platform_settings that win.
    |
    */

    'registration' => [
        'mode' => env('MICHICAST_REGISTRATION', 'open'),
        'daily_cap' => env('MICHICAST_REGISTRATION_DAILY_CAP'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Organization Approval
    |--------------------------------------------------------------------------
    |
    | When on, a new organization starts disabled (read-only, no broadcasts)
    | until a platform admin approves it at /admin/organizations. Admins'
    | own organizations are approved straight away. Turn it off for
    | self-hosting or local development.
    |
    */

    'organizations' => [
        'require_approval' => filter_var(env('MICHICAST_ORGANIZATIONS_REQUIRE_APPROVAL', true), FILTER_VALIDATE_BOOL),
    ],

    /*
    |--------------------------------------------------------------------------
    | Due Project Dispatch
    |--------------------------------------------------------------------------
    |
    | The scheduler ticks every minute and claims due projects. With
    | runs_on_queue on, each claim becomes a job; otherwise the claim is run
    | inline within the time budget. A stale claim is reclaimed after this
    | many seconds so a crashed or lost job does not stick.
    |
    */

    'dispatch' => [
        'time_budget' => (int) env('DISPATCH_TIME_BUDGET', 50),
        'stale_claim_after' => (int) env('DISPATCH_STALE_CLAIM_AFTER', 120),
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery Retry
    |--------------------------------------------------------------------------
    |
    | Transient destination failures are retried inline within the dispatch
    | time budget. Prefer the provider's retry-after hint when present; the
    | backoff below is the fallback wait between attempts.
    |
    */

    'retry' => [
        'max_attempts' => (int) env('DELIVERY_RETRY_MAX_ATTEMPTS', 3),
        'backoff_seconds' => (int) env('DELIVERY_RETRY_BACKOFF_SECONDS', 2),
    ],

    /*
    |--------------------------------------------------------------------------
    | Failure Auto-Pause
    |--------------------------------------------------------------------------
    |
    | A broadcast that fails this many times in a row is disabled with a
    | recorded reason. The default sits above a two-hour outage at one
    | dispatch tick per minute so a temporary provider outage does not pause
    | a healthy route.
    |
    */

    'failure' => [
        'broadcast_pause_after' => (int) env('BROADCAST_PAUSE_AFTER_FAILURES', 150),
    ],

    /*
    |--------------------------------------------------------------------------
    | Broadcast Preview
    |--------------------------------------------------------------------------
    |
    | Preview fetches live source items, applies filters and transforms, and
    | shows the most recent few without publishing. Keep the window small so
    | a preview request stays cheap.
    |
    */

    'preview' => [
        'item_limit' => (int) env('BROADCAST_PREVIEW_ITEM_LIMIT', 5),
    ],

    /*
    |--------------------------------------------------------------------------
    | Source Providers
    |--------------------------------------------------------------------------
    |
    | Source types are resolved through the registry by the key used here, so
    | adding a provider is a line in this list rather than a change to domain
    | code. Tests may register additional providers at runtime.
    |
    */

    'sources' => [
        'rss' => RssSourceProvider::class,
        'reddit' => RedditSourceProvider::class,
        'twitter' => TwitterSourceProvider::class,
        'web_page' => WebPageSourceProvider::class,
        'youtube' => YouTubeSourceProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Destination Providers
    |--------------------------------------------------------------------------
    |
    | Destination types are resolved the same way sources are. The recording
    | destination keeps what it was asked to publish instead of sending it,
    | useful in tests. Telegram, Discord and webhooks are the live destinations.
    |
    */

    'destinations' => [
        // Telegram first: the registry's first offered type is the form default.
        'telegram' => TelegramDestinationProvider::class,
        'discord' => DiscordDestinationProvider::class,
        'webhook' => WebhookDestinationProvider::class,
        'recording' => RecordingDestinationProvider::class,
    ],

    /*
    | Optional destination types (#202). `recording` is shown to users as
    | "Activity log (testing)": it keeps each message in the broadcast's delivery
    | history instead of sending it, so it is offered in every environment.
    | Set MICHICAST_TEST_DESTINATIONS=false to stop offering it for new
    | destinations; existing ones always keep working.
    */

    'test_destinations' => ['recording'],

    'test_destinations_enabled' => (bool) env('MICHICAST_TEST_DESTINATIONS', true),

    /*
    |--------------------------------------------------------------------------
    | Organization Quotas
    |--------------------------------------------------------------------------
    |
    | Named plans are limit sets for each QuotaMetric. New organizations get
    | default_plan. Null in a plan means unlimited for that metric. Per-
    | organization exceptions live in organization_quota_overrides, not here.
    | Free-plan numbers stay modest so a public droplet is not an open relay;
    | override any of them with the QUOTA_FREE_* env keys below.
    |
    | Rate metrics (source_fetches, deliveries) are caps per UTC calendar
    | period: daily (resets at UTC midnight), weekly (Monday 00:00 UTC) or
    | monthly (the 1st, 00:00 UTC). plan_periods sets each plan's period and
    | defaults to monthly; admins can pick another period per organization
    | (organization_quota_periods, #196). The rest are caps on how many records
    | may exist at once. Usage rows live in organization_usage (#160).
    |
    */

    'quotas' => [
        // Cap on organizations one non-admin user may own (Role::Owner).
        'organizations_per_user' => (int) env('QUOTA_ORGANIZATIONS_PER_USER', 3),
        'default_plan' => env('QUOTA_DEFAULT_PLAN', 'free'),
        'plans' => [
            'free' => [
                // Live fetches per period across every source provider.
                'source_fetches' => (int) env('QUOTA_FREE_SOURCE_FETCHES', 10),
                // Items published to any destination per period.
                'deliveries' => (int) env('QUOTA_FREE_DELIVERIES', 10),
                // Enabled broadcasts across the organization.
                'active_broadcasts' => (int) env('QUOTA_FREE_ACTIVE_BROADCASTS', 10),
                'sources' => (int) env('QUOTA_FREE_SOURCES', 10),
                'destinations' => (int) env('QUOTA_FREE_DESTINATIONS', 5),
                'members' => (int) env('QUOTA_FREE_MEMBERS', 5),
            ],
            'unlimited' => [
                'source_fetches' => null,
                'deliveries' => null,
                'active_broadcasts' => null,
                'sources' => null,
                'destinations' => null,
                'members' => null,
            ],
        ],
        // Period each plan's rate metrics are counted over: daily, weekly or monthly.
        'plan_periods' => [
            'free' => [
                'source_fetches' => env('QUOTA_FREE_SOURCE_FETCHES_PERIOD', 'monthly'),
                'deliveries' => env('QUOTA_FREE_DELIVERIES_PERIOD', 'monthly'),
            ],
            'unlimited' => [
                'source_fetches' => 'monthly',
                'deliveries' => 'monthly',
            ],
        ],
    ],

];
