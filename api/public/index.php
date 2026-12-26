<?php

/*
 * Copyright (c) 2026 Nadeshiko
 * Licensed under the EUPL.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

use App\Announcements\PdoAnnouncementRepository;
use App\App\Http\AuthPageRenderer;
use App\App\Http\ErrorPageHandler;
use App\App\Http\HomeHandler;
use App\App\Http\HttpSupport;
use App\App\Http\HtmlErrorMiddleware;
use App\App\Middleware\PageVisibilityMiddleware;
use App\App\Http\OnlinePlayerList;
use App\App\Http\ProfileSessionResolver;
use App\App\Http\Support\ArmoryVisibilityGate;
use App\App\Http\StatusHandler;
use App\App\Http\PlayerMapHandler;
use App\App\Http\StatusPageHandler;
use App\App\Middleware\SecurityHeadersMiddleware;
use App\App\Routes;
use App\App\Wiring\AdminOpsHandlerWiring;
use App\App\Wiring\AdminSettingsHandlerWiring;
use App\App\Wiring\AnnouncementsHandlerWiring;
use App\App\Wiring\ArmoryHandlerWiring;
use App\App\Wiring\AuditViewerHandlerWiring;
use App\App\Wiring\AuthFlowHandlerWiring;
use App\App\Wiring\AuthHandlersWiring;
use App\App\Wiring\DataExportHandlerWiring;
use App\App\Wiring\HealthHandlerWiring;
use App\App\Wiring\LeaderboardsHandlerWiring;
use App\App\Wiring\MailerWiring;
use App\App\Wiring\OAuthHandlerWiring;
use App\App\Wiring\OAuthProviderWiring;
use App\App\Wiring\PasskeyHandlerWiring;
use App\App\Wiring\PlayerToolsHandlerWiring;
use App\App\Wiring\ProfileHandlerWiring;
use App\App\Wiring\ProductionGuardWiring;
use App\App\Wiring\PublicPageHandlerWiring;
use App\App\Wiring\RateLimitWiring;
use App\App\Wiring\RouteHandlers;
use App\App\Wiring\SessionWiring;
use App\App\Wiring\SettingsValues;
use App\App\Wiring\SoapGatewayWiring;
use App\App\Wiring\StatusWiring;
use App\App\Wiring\SteamProviderWiring;
use App\App\Wiring\StoredEmailLookupWiring;
use App\App\Wiring\TrustedProxiesWiring;
use App\App\Wiring\TurnstileWiring;
use App\App\Wiring\ViewWiring;
use App\Auth\BreachPasswordChecker;
use App\Auth\OAuth\OAuthStateService;
use App\Auth\OAuth\PdoOAuthIdentityRepository;
use App\Auth\Passkey\PdoPasskeyChallengeRepository;
use App\Auth\Passkey\PdoPasskeyCredentialRepository;
use App\Auth\PasswordPolicy;
use App\Auth\PdoAccountRepository;
use App\Auth\PdoAdminAccountRepository;
use App\Auth\PdoCmsAccountRepository;
use App\Auth\PdoSecurityEventRepository;
use App\Auth\PdoTokenRepository;
use App\Auth\PdoWebsiteBanRepository;
use App\Armory\Armory;
use App\Armory\ArmoryCharacterRepositoryInterface;
use App\Armory\ArmoryDbc;
use App\Armory\PdoArmoryCharacterRepository;
use App\Characters\BotExclusionService;
use App\Characters\PdoBotExclusionRepository;
use App\Characters\PdoCharacterRepository;
use App\Characters\PdoMailboxRepository;
use App\Database\ConnectionFactory;
use App\Modules\ModuleLoader;
use App\Modules\ModuleMiddleware;
use App\Modules\ModuleRegistry;
use App\Leaderboard\PdoLeaderboardRepository;
use App\Mail\EmailTokenLinkFactory;
use App\Mail\AuthMailComposer;
use App\Mail\MailBranding;
use App\Mail\MailTheme;
use App\RateLimit\PdoRateLimiter;
use App\Session\PdoSessionRepository;
use App\Session\CsrfService;
use App\Session\SessionService;
use App\Settings\DesignTokens;
use App\Settings\PdoSiteSettingsRepository;
use App\Settings\SettingsEncryption;
use App\Settings\SettingsFormReader;
use App\Settings\SettingsFormValues;
use App\Settings\SiteSettingsService;
use App\Status\PdoOnlineCountReader;
use App\Status\RealmStatusService;
use App\Status\StatusCache;
use App\Tool\PdoToolAuditRepository;
use Slim\Factory\AppFactory;
use Slim\Handlers\ErrorHandler;
use Slim\Psr7\Factory\ResponseFactory;

// PHP's built-in server (local development) routes every request
// through this file. Let it serve real static files itself instead,
// or /assets/* reaches Slim and 404s.
if (PHP_SAPI === 'cli-server') {
    $requestedPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $extension = is_string($requestedPath) ? strtolower(pathinfo($requestedPath, PATHINFO_EXTENSION)) : '';
    if (is_string($requestedPath)
        && !str_contains($requestedPath, '..')
        && in_array($extension, ['css', 'js', 'woff2', 'png', 'jpg', 'jpeg', 'svg', 'ico', 'webp', 'avif', 'txt', 'xml', 'dzi'], true)
        && is_file(__DIR__ . $requestedPath)) {
        // Serving the file here (instead of returning false) keeps the
        // cache headers: the built-in server drops them on its own
        // static path.
        $staticFile = __DIR__ . $requestedPath;
        $modified = (int) @filemtime($staticFile);
        header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');
        header(str_starts_with($requestedPath, '/assets/armory/icons/')
            ? 'Cache-Control: public, max-age=604800'
            : 'Cache-Control: public, max-age=3600');
        $ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
        if (is_string($ifModifiedSince) && $modified <= (int) strtotime($ifModifiedSince)) {
            http_response_code(304);

            return true;
        }
        $mimeTypes = [
            'css' => 'text/css; charset=UTF-8', 'js' => 'text/javascript; charset=UTF-8',
            'woff2' => 'font/woff2', 'png' => 'image/png', 'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon',
            'webp' => 'image/webp', 'avif' => 'image/avif', 'txt' => 'text/plain; charset=UTF-8',
            'xml' => 'application/xml', 'dzi' => 'application/xml',
        ];
        header('Content-Type: ' . $mimeTypes[$extension]);
        header('Content-Length: ' . (string) filesize($staticFile));
        readfile($staticFile);

        return true;
    }
}

require __DIR__ . '/../vendor/autoload.php';

$app = AppFactory::create(new ResponseFactory());

$view = ViewWiring::addTo($app, __DIR__ . '/../templates');

$moduleRegistry = new ModuleRegistry();
$loadedModules = (new ModuleLoader())->load(trim((string) getenv('MODULES_DIR')), $moduleRegistry);
unset($loadedModules);

$clock = static fn (): DateTimeImmutable => new DateTimeImmutable();
$envValue = static function (string $name): string {
    $value = getenv($name);

    return $value === false ? '' : $value;
};
$isProduction = strtolower(trim($envValue('APP_ENV'))) === 'production';
$handlers = null;
$statusHandler = new StatusHandler(null, null, $clock);
$statusPageHandler = null;
$playerMapHandler = null;
$profileSessions = $profileStepUp = $profileCharacters = $securityActivity = $claimHandler = null;
$oauthHandler = $passwordChangeHandler = $emailChangeHandler = null;
$characterDetailHandler = $guildViewerHandler = $armorySearchHandler = null;
$playerToolsHandler = $healthHandler = $privacyHandler = $licenceHandler = null;
$downloadsHandler = $featuresHandler = $commandsHandler = null;
$passkeyHandler = $announcementsHandler = null;
$auditViewerHandler = $adminSettingsHandler = $adminOpsHandler = null;
$leaderboardsHandler = $steamHandler = $dataExportHandler = $sitemapHandler = null;
/**
 * Path prefix to enabled, filled from the settings when the database is
 * reachable; an empty map leaves every page on.
 *
 * @var array<string, bool> $pageVisibility
 */
$pageVisibility = [];

try {
    ProductionGuardWiring::assertDatabaseConfiguration($isProduction, $envValue);

    $cmsPdo = ConnectionFactory::createCmsConnection();
    $acorePdo = ConnectionFactory::createAcoreAuthConnection();

    $healthHandler = HealthHandlerWiring::create($cmsPdo);

    // The characters database only feeds status and the characters
    // page. Its failure must never disable authentication, so it is
    // wired in its own try and degrades to the null-service status
    // handler and an omitted characters route.
    $charactersPdo = null;
    try {
        $charactersPdo = ConnectionFactory::createAcoreCharactersConnection();
    } catch (Throwable $charactersException) {
        error_log(
            'nadeshiko-cms: characters database unavailable (' . $charactersException::class
            . '); status and character pages degraded',
        );
    }

    $accountRepository = new PdoAccountRepository($acorePdo);
    $cmsAccounts = new PdoCmsAccountRepository($cmsPdo);
    $sessionRepository = new PdoSessionRepository($cmsPdo);
    $tokenRepository = new PdoTokenRepository($cmsPdo);
    // One ban repository for every gate: password login, OAuth, Steam,
    // passkeys, profile resolution and admin actions all read the same
    // table through this instance.
    $websiteBans = new PdoWebsiteBanRepository($cmsPdo);

    $siteSettings = new SiteSettingsService(
        new PdoSiteSettingsRepository($cmsPdo),
        new SettingsEncryption(static fn (): string => $envValue('APP_KEY')),
    );
    $settings = new SettingsValues($siteSettings, $envValue);
    $pageVisibility = [
        '/connect' => $siteSettings->getBool('pages.connect_enabled', true),
        '/announcements' => $siteSettings->getBool('pages.announcements_enabled', true),
        '/changelog' => $siteSettings->getBool('pages.changelog_enabled', true),
        '/armory' => $siteSettings->getBool('pages.armory_enabled', true),
        '/boards' => $siteSettings->getBool('pages.boards_enabled', true),
        '/tools' => $siteSettings->getBool('pages.tools_enabled', true),
        '/map' => $siteSettings->getBool('pages.map_enabled', true),
        '/downloads' => $siteSettings->getBool('pages.downloads_enabled', true),
        '/features' => $siteSettings->getBool('pages.features_enabled', true),
        '/commands' => $siteSettings->getBool('pages.commands_enabled', true),
    ];

    $statusCache = StatusWiring::cache(
        $envValue('STATUS_CACHE_DIR'),
        $clock,
        $siteSettings->getInt('realm.status_cache_seconds', StatusCache::DEFAULT_TTL_SECONDS) ?? StatusCache::DEFAULT_TTL_SECONDS,
    );

    $realmHost = trim($envValue('REALM_HOST'));

    if ($charactersPdo !== null) {
        $statusHandler = StatusWiring::handler(
            new PdoOnlineCountReader(
                $charactersPdo,
                botExclusions: new BotExclusionService(new PdoBotExclusionRepository($cmsPdo), $siteSettings),
            ),
            $statusCache,
            $realmHost,
            $clock,
            $siteSettings->getInt('realm.probe_auth_port', RealmStatusService::DEFAULT_AUTH_PORT) ?? RealmStatusService::DEFAULT_AUTH_PORT,
            $siteSettings->getInt('realm.probe_world_port', RealmStatusService::DEFAULT_WORLD_PORT) ?? RealmStatusService::DEFAULT_WORLD_PORT,
        );
    }

    // Admin-chosen colour overrides from the settings page, applied over
    // tokens.css. Validated hex values only, so the block is safe as raw.
    $view->getEnvironment()->addGlobal('design_tokens_css', DesignTokens::renderStored($siteSettings));
    $view->getEnvironment()->addGlobal(
        'appearance_theme',
        SettingsFormReader::appearanceTheme($siteSettings->getPlain('appearance.theme')),
    );
    // The realm's display name fills the brand_name slot every template
    // already reads; an empty value leaves each template's own default.
    $view->getEnvironment()->addGlobal(
        'brand_name',
        $siteSettings->getPlain('realm.display_name', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'realm_name',
        $siteSettings->getPlain('realm.name', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'home_tagline',
        $siteSettings->getPlain('home.tagline', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'game_version',
        $siteSettings->getPlain('realm.game_version', '') ?? '',
    );
    foreach (['wordmark_font', 'wordmark_image', 'favicon'] as $brandingKind) {
        $view->getEnvironment()->addGlobal(
            'branding_' . $brandingKind,
            $siteSettings->getPlain('branding.' . $brandingKind, '') ?? '',
        );
    }
    $view->getEnvironment()->addGlobal(
        'branding_wordmark_text',
        $siteSettings->getPlain('branding.wordmark_text', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'branding_wordmark_align',
        $siteSettings->getPlain('branding.wordmark_align', '') ?? '',
    );
    // Header sign-out: the session and its CSRF token are already in
    // the browser's cookies, so no extra lookup is needed to know the
    // header may offer them. A stale cookie simply fails the POST's
    // CSRF check, the same answer as any expired form.
    // The signed-in flag is set below once the session service exists,
    // because a stale cookie from an expired session must not claim a
    // sign-in.
    $view->getEnvironment()->addGlobal(
        'session_csrf_hint',
        (string) ($_COOKIE[CsrfService::SESSION_CSRF_COOKIE_NAME] ?? ''),
    );
    // Hero art and short server facts for the landing page, configured
    // per deployment. HOME_SERVER_INFO is comma-separated label:value
    // pairs (for example "Server type:PvE,Player bots:Yes").
    $view->getEnvironment()->addGlobal('hero_image', $envValue('HOME_HERO_IMAGE'));
    $view->getEnvironment()->addGlobal('info_image', $envValue('HOME_INFO_IMAGE'));
    $view->getEnvironment()->addGlobal('realmlist_host', $envValue('REALMLIST_HOST'));
    $view->getEnvironment()->addGlobal('download_url', $envValue('DOWNLOAD_URL'));
    $view->getEnvironment()->addGlobal('pages_connect_enabled', $siteSettings->getBool('pages.connect_enabled', true));
    $view->getEnvironment()->addGlobal('pages_armory_enabled', $siteSettings->getBool('pages.armory_enabled', true));
    $view->getEnvironment()->addGlobal('pages_boards_enabled', $siteSettings->getBool('pages.boards_enabled', true));
    $view->getEnvironment()->addGlobal('pages_changelog_enabled', $siteSettings->getBool('pages.changelog_enabled', true));
    $view->getEnvironment()->addGlobal('pages_map_enabled', $siteSettings->getBool('pages.map_enabled', true));
    $view->getEnvironment()->addGlobal('pages_downloads_enabled', $siteSettings->getBool('pages.downloads_enabled', true));
    $view->getEnvironment()->addGlobal('pages_features_enabled', $siteSettings->getBool('pages.features_enabled', true));
    $view->getEnvironment()->addGlobal('pages_commands_enabled', $siteSettings->getBool('pages.commands_enabled', true));
    $view->getEnvironment()->addGlobal('nav_connect_link', $siteSettings->getBool('nav.connect_link', true));
    $view->getEnvironment()->addGlobal('nav_armory_link', $siteSettings->getBool('nav.armory_link', true));
    $view->getEnvironment()->addGlobal('nav_boards_link', $siteSettings->getBool('nav.boards_link', true));
    $view->getEnvironment()->addGlobal('show_changelog_link', $siteSettings->getBool('nav.changelog_link', true));
    $view->getEnvironment()->addGlobal('nav_map_link', $siteSettings->getBool('nav.map_link', true));
    $view->getEnvironment()->addGlobal('nav_downloads_link', $siteSettings->getBool('nav.downloads_link', true));
    $view->getEnvironment()->addGlobal('nav_features_link', $siteSettings->getBool('nav.features_link', true));
    $view->getEnvironment()->addGlobal('nav_commands_link', $siteSettings->getBool('nav.commands_link', true));
    $view->getEnvironment()->addGlobal('nav_order', SettingsFormValues::navOrder($siteSettings->getPlain('nav.order')));
    $view->getEnvironment()->addGlobal('show_online_count', $siteSettings->getBool('realm.show_online_count', true));
    $serverInfo = [];
    foreach (explode(',', $envValue('HOME_SERVER_INFO')) as $pair) {
        $parts = explode(':', $pair, 2);
        if (count($parts) === 2 && trim($parts[0]) !== '' && trim($parts[1]) !== '') {
            $serverInfo[] = ['label' => trim($parts[0]), 'value' => trim($parts[1])];
        }
    }
    $view->getEnvironment()->addGlobal('server_info', $serverInfo);
    // The realm's display name fills the brand_name slot every template
    // already reads; an empty value leaves each template's own default.
    $view->getEnvironment()->addGlobal(
        'brand_name',
        $siteSettings->getPlain('realm.display_name', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'realm_name',
        $siteSettings->getPlain('realm.name', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'home_tagline',
        $siteSettings->getPlain('home.tagline', '') ?? '',
    );
    $view->getEnvironment()->addGlobal(
        'game_version',
        $siteSettings->getPlain('realm.game_version', '') ?? '',
    );

    ProductionGuardWiring::assertApplicationConfiguration($isProduction, $settings, $envValue);

    $turnstile = TurnstileWiring::create($settings);
    $mailer = MailerWiring::create($settings, $isProduction);
    $appUrl = $envValue('APP_URL');
    $emailLinks = new EmailTokenLinkFactory($appUrl !== '' ? $appUrl : 'https://wow.example.com');
    $storedEmailLookup = StoredEmailLookupWiring::create($acorePdo);

    // Rate limiting is mandatory in this wiring: disabling it is
    // a wiring error and falls through to the fail-closed
    // defaults below, never a silent null limiter.
    RateLimitWiring::assertEnabled($envValue);
    $rateLimiter = new PdoRateLimiter($cmsPdo, RateLimitWiring::createPolicy($clock, $siteSettings));

    $sessionDependencies = SessionWiring::create(
        $sessionRepository,
        $siteSettings,
        $clock,
        $envValue,
        $isProduction,
    );
    $sessionService = $sessionDependencies['sessionService'];
    $csrfService = $sessionDependencies['csrfService'];
    $tokenService = $sessionDependencies['tokenService'];
    $trustedProxiesProvider = TrustedProxiesWiring::provider($envValue);

    // The header offers profile and sign-out only for a live,
    // verified session: the cookie alone outlives an expired
    // session, and a claim-restricted one cannot open profile pages,
    // so both show the signed-out actions instead.
    $headerSessionToken = (string) ($_COOKIE[SessionService::COOKIE_NAME] ?? '');
    $headerSession = $headerSessionToken === '' ? null : $sessionService->find($headerSessionToken);
    $view->getEnvironment()->addGlobal(
        'signed_in_hint',
        $headerSession !== null && !$headerSession->claimRestricted,
    );

    $oauth = (new OAuthProviderWiring($siteSettings, $envValue, $appUrl))->build();
    $oauthProvidersProvider = static fn (): array => $oauth->names;

    $securityEventsRepository = new PdoSecurityEventRepository($cmsPdo);
    $passwordPolicy = new PasswordPolicy(new BreachPasswordChecker(BreachPasswordChecker::streamTransport()));

    $mailBrandName = $settings->plain('branding.wordmark_text');
    if ($mailBrandName === '') {
        $mailBrandName = $settings->plain('realm.display_name');
    }
    $mailTheme = new MailTheme(MailBranding::fromEnvironment($envValue, $mailBrandName));
    $authMail = new AuthMailComposer($emailLinks, $mailTheme);

    $handlers = AuthHandlersWiring::create(
        $accountRepository,
        $sessionService,
        $turnstile,
        $passwordPolicy,
        $tokenService,
        $tokenRepository,
        $csrfService,
        $mailer,
        $emailLinks,
        $rateLimiter,
        $storedEmailLookup,
        $securityEventsRepository,
        $cmsAccounts,
        $oauthProvidersProvider,
        $trustedProxiesProvider,
        $websiteBans,
        $authMail,
        static fn (): bool => $siteSettings->getBool('registration_enabled', true),
        static fn (): string => $settings->storedThenEnvironment('turnstile.site_key', 'TURNSTILE_SITE_KEY'),
    );

    $httpSupport = new HttpSupport($csrfService, $sessionService, $turnstile, $rateLimiter, $trustedProxiesProvider);
    $pageRenderer = new AuthPageRenderer(
        $csrfService,
        null,
        static fn (): string => $settings->storedThenEnvironment('turnstile.site_key', 'TURNSTILE_SITE_KEY'),
    );
    $profileResolver = new ProfileSessionResolver($sessionService, $httpSupport, $websiteBans);
    $armoryVisibilityGate = new ArmoryVisibilityGate($profileResolver, $siteSettings);

    $authFlow = new AuthFlowHandlerWiring(
        $sessionService,
        $httpSupport,
        $pageRenderer,
        $cmsAccounts,
        $tokenService,
        $tokenRepository,
        $mailer,
        $emailLinks,
        $accountRepository,
        $passwordPolicy,
        $securityEventsRepository,
        $websiteBans,
        $storedEmailLookup,
        $authMail,
    );
    $claimHandler = $authFlow->claim();
    $passwordChangeHandler = $authFlow->passwordChange();
    $emailChangeHandler = $authFlow->emailChange();

    $adminRepository = new PdoAdminAccountRepository($cmsPdo);
    $profileWiring = new ProfileHandlerWiring(
        $sessionService,
        $sessionRepository,
        $httpSupport,
        $pageRenderer,
        $accountRepository,
        $securityEventsRepository,
        $profileResolver,
        $adminRepository,
    );
    $profileSessions = $profileWiring->sessions();
    $profileStepUp = $profileWiring->stepUp();
    $securityActivity = $profileWiring->securityActivity();
    $profileSignInMethods = $profileWiring->signInMethods(
        new PdoOAuthIdentityRepository($cmsPdo),
        $oauthProvidersProvider,
    );

    $oauthWiring = new OAuthHandlerWiring(
        $oauth->providers,
        new OAuthStateService(static fn (): string => $envValue('APP_KEY'), $clock),
        new PdoOAuthIdentityRepository($cmsPdo),
        $accountRepository,
        $sessionService,
        $csrfService,
        $pageRenderer,
        $securityEventsRepository,
        $cmsAccounts,
        $httpSupport,
        $clock,
        $rateLimiter,
        $websiteBans,
    );
    if ($oauth->providers !== []) {
        $oauthHandler = $oauthWiring->handler();
    }
    if ($oauth->steamEnabled) {
        $steamHandler = $oauthWiring->steam(
            SteamProviderWiring::create($oauth->steamRealm, $oauth->steamReturnTo),
        );
    }

    $characterRepository = null;
    $characterDumpTool = null;
    $armoryCharacterHandler = null;
    if ($charactersPdo !== null) {
        $characterRepository = new PdoCharacterRepository($charactersPdo);
        $botExclusions = new BotExclusionService(new PdoBotExclusionRepository($cmsPdo), $siteSettings);
        $onlinePlayers = new OnlinePlayerList(null, $botExclusions);
        $profileCharacters = $profileWiring->characters($characterRepository, $botExclusions);
        $armoryWiring = new ArmoryHandlerWiring(
            $profileResolver,
            $characterRepository,
            $botExclusions,
            $pageRenderer,
            $siteSettings,
            $httpSupport,
            new PdoLeaderboardRepository($cmsPdo),
            $onlinePlayers,
            static fn (): PDO => ConnectionFactory::createAcoreWorldConnection(),
            gate: $armoryVisibilityGate,
            armoryRepositoryFactory: static fn (Armory $armory, ArmoryDbc $dbc): ArmoryCharacterRepositoryInterface => new PdoArmoryCharacterRepository($armory, $dbc),
        );
        $characterDetailHandler = $armoryWiring->characterDetail();
        $guildViewerHandler = $armoryWiring->guildViewer();
        $armorySearchHandler = $armoryWiring->search();
        $armoryCharacterHandler = $armoryWiring->characterPage($charactersPdo, $acorePdo);

        if (trim($envValue('SOAP_ENDPOINT')) !== '') {
            $toolAuditRepository = new PdoToolAuditRepository($cmsPdo);
            $soapGateway = SoapGatewayWiring::create(
                $envValue('SOAP_ENDPOINT'),
                $envValue('SOAP_USERNAME'),
                $envValue('SOAP_PASSWORD'),
                $toolAuditRepository,
                $clock,
            );
            $playerTools = (new PlayerToolsHandlerWiring(
                $profileResolver,
                $httpSupport,
                $characterRepository,
                $pageRenderer,
                $botExclusions,
                $siteSettings,
                $toolAuditRepository,
            ))->build(
                $soapGateway,
                new PdoMailboxRepository($charactersPdo, $envValue('DB_ACORE_WORLD_NAME')),
            );
            $playerToolsHandler = $playerTools['playerTools'];
            $characterDumpTool = $playerTools['characterDump'];
        }
    }

    $onlinePlayers ??= new OnlinePlayerList(
        null,
        isset($botExclusions) ? $botExclusions : null,
    );
    $announcementRepository = new PdoAnnouncementRepository($cmsPdo);
    $homeHandler = new HomeHandler(
        $pageRenderer,
        $statusHandler,
        $characterRepository,
        $onlinePlayers,
        $announcementRepository,
        $siteSettings,
    );
    $statusPageHandler = new StatusPageHandler(
        $pageRenderer,
        $statusHandler,
        $characterRepository,
        $onlinePlayers,
        $siteSettings,
        gate: $armoryVisibilityGate,
    );
    $playerMapHandler = new PlayerMapHandler(
        $pageRenderer,
        $characterRepository,
        $onlinePlayers,
        $siteSettings,
        resolver: $profileResolver,
        gate: $armoryVisibilityGate,
    );

    $publicPages = new PublicPageHandlerWiring(
        $pageRenderer,
        trim($envValue('SOURCE_REPO_URL')),
        $appUrl,
    );
    $privacyHandler = $publicPages->privacy();
    $licenceHandler = $publicPages->licence();
    $downloadsHandler = $publicPages->downloads();
    $featuresHandler = $publicPages->features();
    $commandsHandler = $publicPages->commands();
    $sitemapHandler = $publicPages->sitemap();

    $announcementsHandler = (new AnnouncementsHandlerWiring(
        $profileResolver,
        $adminRepository,
        $announcementRepository,
        $httpSupport,
        $pageRenderer,
        $accountRepository,
    ))->handler();
    $auditViewerHandler = (new AuditViewerHandlerWiring(
        $profileResolver,
        $adminRepository,
        $securityEventsRepository,
        new PdoToolAuditRepository($cmsPdo),
        $pageRenderer,
    ))->handler();
    $adminSettingsHandler = (new AdminSettingsHandlerWiring(
        $profileResolver,
        $adminRepository,
        $siteSettings,
        $httpSupport,
        $pageRenderer,
        $mailer,
        $accountRepository,
        $storedEmailLookup,
    ))->handler();
    $adminOpsHandler = (new AdminOpsHandlerWiring(
        $profileResolver,
        $adminRepository,
        $websiteBans,
        $accountRepository,
        $sessionService,
        $sessionRepository,
        $httpSupport,
        $tokenService,
        $tokenRepository,
        $mailer,
        $emailLinks,
        $rateLimiter,
        $characterRepository,
        $characterDumpTool,
        $storedEmailLookup,
    ))->handler();
    $leaderboardsHandler = (new LeaderboardsHandlerWiring(
        $profileResolver,
        new PdoLeaderboardRepository($cmsPdo),
        $pageRenderer,
        $characterRepository,
    ))->handler();

    if (trim($envValue('WEBAUTHN_RP_ID')) !== ''
        && trim($envValue('WEBAUTHN_RP_NAME')) !== ''
        && trim($envValue('WEBAUTHN_ORIGIN')) !== '') {
        $passkeyHandler = (new PasskeyHandlerWiring(
            $sessionService,
            $httpSupport,
            $pageRenderer,
            new PdoPasskeyCredentialRepository($cmsPdo),
            new PdoPasskeyChallengeRepository($cmsPdo),
            $accountRepository,
            $securityEventsRepository,
            $cmsAccounts,
            $clock,
            trim($envValue('WEBAUTHN_RP_ID')),
            trim($envValue('WEBAUTHN_RP_NAME')),
            trim($envValue('WEBAUTHN_ORIGIN')),
            $websiteBans,
        ))->handler();
    }

    $dataExportHandler = (new DataExportHandlerWiring(
        $profileResolver,
        $accountRepository,
        $cmsAccounts,
        $sessionRepository,
        $securityEventsRepository,
        new PdoOAuthIdentityRepository($cmsPdo),
        new PdoPasskeyCredentialRepository($cmsPdo),
        new PdoToolAuditRepository($cmsPdo),
        $charactersPdo !== null ? new PdoCharacterRepository($charactersPdo) : null,
    ))->handler();
} catch (Throwable $exception) {
    error_log(
        'nadeshiko-cms: database wiring unavailable (' . $exception::class
        . '); using fail-closed defaults',
    );
    $handlers = null;
    $profileSessions = $profileStepUp = $profileCharacters = $securityActivity = $claimHandler = null;
    $oauthHandler = $passwordChangeHandler = $emailChangeHandler = null;
    $characterDetailHandler = $guildViewerHandler = $armorySearchHandler = $armoryCharacterHandler = null;
    $playerToolsHandler = $healthHandler = $privacyHandler = $licenceHandler = null;
    $downloadsHandler = $featuresHandler = $commandsHandler = null;
    $passkeyHandler = $announcementsHandler = null;
    $auditViewerHandler = $adminSettingsHandler = $adminOpsHandler = null;
    $leaderboardsHandler = $steamHandler = $dataExportHandler = $sitemapHandler = null;
    $profileSignInMethods = null;
    $statusHandler = new StatusHandler(null, null, $clock);
    $statusPageHandler = null;
    $playerMapHandler = null;
    $homeHandler = null;
}

Routes::register($app, $handlers, new RouteHandlers(
    status: $statusHandler,
    statusPage: $statusPageHandler,
    playerMap: $playerMapHandler,
    profileSessions: $profileSessions,
    profileStepUp: $profileStepUp,
    profileCharacters: $profileCharacters,
    securityActivity: $securityActivity,
    claimHandler: $claimHandler,
    oauthHandler: $oauthHandler,
    passwordChange: $passwordChangeHandler,
    emailChange: $emailChangeHandler,
    characterDetail: $characterDetailHandler,
    guildViewer: $guildViewerHandler,
    armorySearch: $armorySearchHandler,
    armoryCharacter: $armoryCharacterHandler,
    playerTools: $playerToolsHandler,
    health: $healthHandler,
    privacy: $privacyHandler,
    licence: $licenceHandler,
    passkey: $passkeyHandler,
    announcements: $announcementsHandler,
    auditViewer: $auditViewerHandler,
    adminSettings: $adminSettingsHandler,
    adminOps: $adminOpsHandler,
    leaderboards: $leaderboardsHandler,
    steamAuth: $steamHandler,
    dataExport: $dataExportHandler,
    sitemap: $sitemapHandler,
    home: $homeHandler,
    downloads: $downloadsHandler,
    features: $featuresHandler,
    commands: $commandsHandler,
    signInMethods: $profileSignInMethods,
));

$app->addRoutingMiddleware();

$app->add(new PageVisibilityMiddleware($pageVisibility));

$appEnv = getenv('APP_ENV');
$displayErrors = $appEnv === 'local' || $appEnv === 'dev';
$errorMiddleware = $app->addErrorMiddleware($displayErrors, true, true);
$defaultErrorHandler = $errorMiddleware->getDefaultErrorHandler();
if ($defaultErrorHandler instanceof ErrorHandler) {
    $errorMiddleware->setDefaultErrorHandler(
        new ErrorPageHandler($defaultErrorHandler, $view->getEnvironment(), $app->getResponseFactory()),
    );
}

$app->add(new SecurityHeadersMiddleware());
$app->add(new ModuleMiddleware($moduleRegistry));
$app->add(new HtmlErrorMiddleware($view->getEnvironment(), $app->getResponseFactory()));

$app->run();
