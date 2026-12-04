<?php

namespace WPStaging\Backend;

use WPStaging\Backend\Modules\Jobs\Job;
use WPStaging\Backup\AdminMenuBadge;
use WPStaging\Core\WPStaging;
use WPStaging\Framework\Settings\Settings as SettingsService;
use WPStaging\Framework\Analytics\Actions\AnalyticsStagingReset;
use WPStaging\Framework\Analytics\Actions\AnalyticsStagingUpdate;
use WPStaging\Framework\Assets\Assets;
use WPStaging\Framework\Facades\Hooks;
use WPStaging\Framework\SiteInfo;
use WPStaging\Framework\Security\Auth;
use WPStaging\Framework\Mails\Report\Report;
use WPStaging\Framework\Filesystem\Filters\ExcludeFilter;
use WPStaging\Framework\Filesystem\PathIdentifier;
use WPStaging\Framework\TemplateEngine\TemplateEngine;
use WPStaging\Framework\Utils\Math;
use WPStaging\Framework\Utils\WpDefaultDirectories;
use WPStaging\Framework\Notices\DismissNotice;
use WPStaging\Framework\Job\Exception\ProcessLockedException;
use WPStaging\Staging\Sites;
use WPStaging\Backend\Modules\Jobs\Cancel;
use WPStaging\Backend\Modules\Jobs\CancelUpdate;
use WPStaging\Backend\Modules\Jobs\Cloning;
use WPStaging\Backend\Modules\Jobs\Updating;
use WPStaging\Backend\Modules\Jobs\Scan;
use WPStaging\Backend\Modules\Jobs\Logs;
use WPStaging\Backend\Modules\Jobs\ProcessLock;
use WPStaging\Backend\Modules\SystemInfo;
use WPStaging\Backend\Modules\Views\Tabs\Tabs;
use WPStaging\Backend\Modules\Views\Forms\Settings as FormSettings;
use WPStaging\Backend\Activation;
use WPStaging\Backend\Pro\Modules\Jobs\Processing;
use WPStaging\Backend\Pro\Modules\Jobs\Backups\BackupUploadsDir;
use WPStaging\Backend\Pluginmeta\Pluginmeta;
use WPStaging\Framework\Database\SelectedTables;
use WPStaging\Framework\Utils\Sanitize;
use WPStaging\Backend\Pro\Modules\Jobs\Scan as ScanProModule;
use WPStaging\Basic\Feedback\Feedback;
use WPStaging\Core\CloningJobProvider;
use WPStaging\Framework\Utils\PluginInfo;
use WPStaging\Framework\Security\Nonce;
use WPStaging\Framework\Newsfeed\NewsfeedProvider;
use WPStaging\Framework\Language\Language;
use WPStaging\Framework\Traits\LicenseStatusTrait;
use WPStaging\Pro\License\Licensing;
use function WPStaging\functions\debug_log;





class Administrator
{
    use LicenseStatusTrait;




    const MENU_POSITION_ORDER = 65;




    const MENU_POSITION_ORDER_MULTISITE = 20;




    const FILTER_MAIN_SETTING_TABS = 'wpstg.main_settings_tabs';





    const ADMIN_PAGE_SLUGS = [
        'wpstg_clone',
        'wpstg_backup',
        'wpstg-job-history',
        'wpstg-settings',
        'wpstg-tools',
        'wpstg-welcome',
        'wpstg-restorer',
        'wpstg-license',
        'wpstg-install',
    ];

 
    private $viewsPath;




    private $assets;




    private $auth;




    private $siteInfo;

 
    private $sanitize;

 
    private $report;

 
    private $pluginInfo;

    public function __construct()
    {
        $this->auth       = WPStaging::make(Auth::class);
        $this->assets     = WPStaging::make(Assets::class);
        $this->siteInfo   = WPStaging::make(SiteInfo::class);
        $this->report     = WPStaging::make(Report::class);
        $this->pluginInfo = WPStaging::make(PluginInfo::class);
        $this->viewsPath  = WPSTG_VIEWS_DIR;

        $this->defineHooks();

        $this->sanitize = WPStaging::make(Sanitize::class);

 
        $this->loadMeta();
    }




    public function loadMeta()
    {
        new Pluginmeta();
    }




    private function defineHooks()
    {
        if (!defined('WPSTGPRO_VERSION')) {
            new Activation\Welcome();
        }

        if ($this->pluginInfo->canShowAdminMenu()) {
            add_action("admin_menu", [$this, "addMenu"], 10);
            add_action('network_admin_menu', [$this, "addMenu"]);
        }

        add_action("admin_init", [$this, "upgrade"]);
        add_action("admin_post_wpstg_download_sysinfo", [$this, "downloadSystemInfoAndLogFiles"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked

        if (defined('WPSTGPRO_VERSION') && class_exists('WPStaging\Backend\Pro\WpstgRestoreDownloader')) {
            add_action("admin_post_wpstg_download_restorer", [$this, "downloadWpstgRestoreFile"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        }

        if (!defined('WPSTGPRO_VERSION') && $this->isPluginsPage()) {
            add_filter('admin_footer', [$this, 'loadFeedbackForm']);
        }

 
        add_action("wp_ajax_wpstg_scanning", [$this, "ajaxCloneScan"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_check_clone", [$this, "ajaxCheckCloneDirectoryName"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_restart", [$this, "ajaxRestart"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_update", [$this, "ajaxUpdateProcess"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_reset", [$this, "ajaxResetProcess"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_cloning", [$this, "ajaxStartClone"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_processing", [$this, "ajaxCloneDatabase"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_clone_prepare_directories", [$this, "ajaxPrepareDirectories"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_clone_files", [$this, "ajaxCopyFiles"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_clone_replace_data", [$this, "ajaxReplaceData"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_clone_finish", [$this, "ajaxFinish"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_cancel_clone", [$this, "ajaxCancelClone"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_cancel_update", [$this, "ajaxCancelUpdate"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_hide_rating", [$this, "ajaxHideRating"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_hide_later", [$this, "ajaxHideLaterRating"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_hide_beta", [$this, "ajaxHideBeta"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_logs", [$this, "ajaxLogs"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_send_report", [$this, "ajaxSendReport"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_send_feedback", [$this, "sendFeedback"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_enable_staging_cloning", [$this, "ajaxEnableStagingCloning"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_clone_excludes_settings", [$this, "ajaxCloneExcludesSettings"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_fetch_dir_children", [$this, "ajaxFetchDirChildren"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_modal_error", [$this, "ajaxModalError"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_dismiss_notice", [$this, "ajaxDismissNotice"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_restore_settings", [$this, "ajaxRestoreSettings"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_send_debug_log_report", [$this->report, "ajaxSendDebugLog"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked

 
 
        add_action("wp_ajax_wpstg_scan", [$this, "ajaxPushScan"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_push_tables", [$this, "ajaxPushTables"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_wpstg_push_processing", [$this, "ajaxPushProcessing"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked
        add_action("wp_ajax_nopriv_wpstg_push_processing", [$this, "ajaxPushProcessing"]); // phpcs:ignore WPStaging.Security.AuthorizationChecked

 
 
        if (class_exists('WPStaging\Backend\Pro\Modules\Jobs\Backups\BackupUploadsDir')) {
            add_action(BackupUploadsDir::BACKUP_DELETE_CRON_HOOK_NAME, [$this, "removeOldUploadsBackup"]); // phpcs:ignore WPStaging.Security.FirstArgNotAString -- Cron callback
        }
    }




    public function loadFeedbackForm()
    {
        $form = WPStaging::make(Feedback::class);
        $form->loadForm();
    }




    public function sendFeedback()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        $form = WPStaging::make(Feedback::class);
        $form->sendDeactivateFeedback();
    }






    public function upgrade()
    {
        if (defined('WPSTGPRO_VERSION') && class_exists('WPStaging\Backend\Pro\Upgrade\Upgrade')) {
            $upgrade = WPStaging::make('WPStaging\Backend\Pro\Upgrade\Upgrade');
        } else {
            $upgrade = WPStaging::make('WPStaging\Backend\Upgrade\Upgrade');
        }
        $upgrade->doUpgrade();
    }




    public function addMenu()
    {
        global $wp_version, $menu;
        $logo = 'data:image/svg+xml;base64,PD94bWwgdmVyc2lvbj0iMS4wIiBlbmNvZGluZz0idXRmLTgiPz4KPCFET0NUWVBFIHN2ZyBQVUJMSUMgIi0vL1czQy8vRFREIFNWRyAxLjEvL0VOIiAiaHR0cDovL3d3dy53My5vcmcvR3JhcGhpY3MvU1ZHLzEuMS9EVEQvc3ZnMTEuZHRkIj4KPHN2ZyB2ZXJzaW9uPSIxLjEiIHhtbG5zPSJodHRwOi8vd3d3LnczLm9yZy8yMDAwL3N2ZyIgeG1sbnM6eGxpbms9Imh0dHA6Ly93d3cudzMub3JnLzE5OTkveGxpbmsiIHg9IjBweCIgeT0iMHB4IiB2aWV3Qm94PSIwIDAgMTAwMCAxMDAwIiBlbmFibGUtYmFja2dyb3VuZD0ibmV3IDAgMCAxMDAwIDEwMDAiIHhtbDpzcGFjZT0icHJlc2VydmUiIGZpbGw9Im5vbmUiPgo8Zz48Zz48cGF0aCBzdHlsZT0iZmlsbDojZmZmIiAgZD0iTTEzNy42LDU2MS4zSDEzLjhIMTB2MzA2LjNsOTAuNy04My40QzE4OS42LDkwOC43LDMzNS4zLDk5MCw1MDAsOTkwYzI0OS45LDAsNDU2LjEtMTg3LjEsNDg2LjItNDI4LjhIODYyLjRDODMzLjMsNzM1LjEsNjgyLjEsODY3LjUsNTAwLDg2Ny41Yy0xMjksMC0yNDIuNS02Ni41LTMwOC4xLTE2Ny4ybDE1MS4zLTEzOS4xSDEzNy42eiIvPjxwYXRoIHN0eWxlPSJmaWxsOiNmZmYiICBkPSJNNTAwLDEwQzI1MC4xLDEwLDQzLjksMTk3LjEsMTMuOCw0MzguOGgxMjMuOEMxNjYuNywyNjQuOSwzMTcuOSwxMzIuNSw1MDAsMTMyLjVjMTMyLjksMCwyNDkuMyw3MC41LDMxMy44LDE3Ni4yTDY4My44LDQzOC44aDEyMi41aDU2LjJoMTIzLjhoMy44VjEzMi41bC04Ny43LDg3LjdDODEzLjgsOTMuMSw2NjYuNiwxMCw1MDAsMTB6Ii8+PC9nPjxnPjwvZz48Zz48L2c+PGc+PC9nPjxnPjwvZz48Zz48L2c+PGc+PC9nPjxnPjwvZz48Zz48L2c+PGc+PC9nPjxnPjwvZz48Zz48L2c+PGc+PC9nPjxnPjwvZz48Zz48L2c+PGc+PC9nPjwvZz4KPC9zdmc+';

        $pos = self::MENU_POSITION_ORDER;
        if (is_multisite()) {
            $pos = self::MENU_POSITION_ORDER_MULTISITE;
        }

 
 
        if (version_compare($wp_version, '4.4', '<')) {
            $pos++;
        }

        $proSlug = defined('WPSTGPRO_VERSION') ? 'Pro' : '';

        $defaultPageSlug       = "wpstg_clone";
        $defaultPageCallback   = "getClonePage";
 
        $defaultPageTitle      = "Staging Sites";
        $secondaryPageSlug     = "wpstg_backup";
        $secondaryPageCallback = "getBackupPage";
 
        $secondaryPageTitle    = "Backup &amp; Migration";
 
        $siteInfo = WPStaging::make(SiteInfo::class);
        if ($siteInfo->isHostedOnWordPressCom()) {
            $defaultPageSlug       = "wpstg_backup";
            $defaultPageCallback   = "getBackupPage";
 
            $defaultPageTitle      = "Backup &amp; Migration";
            $secondaryPageSlug     = "wpstg_clone";
            $secondaryPageCallback = "getClonePage";
 
            $secondaryPageTitle    = "Staging Sites";
        }

 
        add_menu_page(
            "WP STAGING",
            esc_html("WP Staging " . $proSlug),
            "manage_options",
            $defaultPageSlug,
            [$this, $defaultPageCallback],
            $logo,
            $pos
        );

        if (defined('WPSTGPRO_VERSION')) {
            foreach ($menu as $key => $item) {
                if ($item[2] === $defaultPageSlug) {
                    $menu[$key][0] = 'WP Staging <sup style="font-size: 65%; line-height: 0;">Pro</sup>';
                    break;
                }
            }
        }

 
        add_submenu_page(
            $defaultPageSlug,
 
            "WP Staging - Staging",
            $defaultPageTitle,
            "manage_options",
            $defaultPageSlug,
            [$this, $defaultPageCallback]
        );

 
        add_submenu_page(
            $defaultPageSlug,
 
            "WP Staging - Backup &amp; Migration",
            $secondaryPageTitle,
            "manage_options",
            $secondaryPageSlug,
            [$this, $secondaryPageCallback]
        );

        if (!is_network_admin()) {
            $this->addBackupFailureBadge();
        }

 
 
        $canUseRemoteSync = defined('WPSTGPRO_VERSION')
            && class_exists(Licensing::class)
            && WPStaging::make(Licensing::class)->isActiveAgencyOrDeveloperPlan();

        if ($canUseRemoteSync) {
            add_submenu_page(
                $defaultPageSlug,
                esc_html__("WP Staging - Remote Sync", "wp-staging"),
                esc_html__("Remote Sync", "wp-staging"),
                "manage_options",
                "wpstg_backup&wpstgOpenRemoteSync=true",
                [$this, "getBackupPage"]
            );

 
 
            add_filter('submenu_file', function ($submenuFile) {
                if (!isset($_GET['page']) || $_GET['page'] !== 'wpstg_backup') {
                    return $submenuFile;
                }

                if (isset($_GET['wpstgOpenRemoteSync']) && $this->sanitize->sanitizeBool($_GET['wpstgOpenRemoteSync'])) {
                    return 'wpstg_backup&wpstgOpenRemoteSync=true';
                }

                return $submenuFile;
            });
        } elseif (current_user_can('manage_options')) {
 
 
 
            global $submenu;
            $remoteSyncDocsUrl = esc_url(Language::localizeDocsUrl('https://wp-staging.com/docs/pull-a-wordpress-site-from-one-server-to-another/'));
            $remoteSyncLabel   = esc_html__("Remote Sync", "wp-staging")
                . ' <span class="wpstg-menu-pro-badge">' . esc_html__("Pro", "wp-staging") . '</span>';
            $submenu[$defaultPageSlug][] = [$remoteSyncLabel, "manage_options", $remoteSyncDocsUrl];

            add_action('admin_head', [$this, 'printRemoteSyncMenuBadgeStyle']);
            add_action('admin_footer', [$this, 'printRemoteSyncMenuBadgeScript']);
        }

 
        add_submenu_page(
            $defaultPageSlug,
            esc_html__("WP Staging - Job History", "wp-staging"),
            esc_html__("Job History", "wp-staging"),
            "manage_options",
            "wpstg-job-history",
            [$this, "getJobHistoryPage"]
        );

 
        add_submenu_page(
            $defaultPageSlug,
            esc_html__("WP Staging - Temporary Logins", "wp-staging"),
            esc_html__("Temporary Logins", "wp-staging"),
            "manage_options",
            "wpstg-settings&tab=temporary-login",
            [$this, "getTempLoginsPage"]
        );

 
        add_submenu_page(
            $defaultPageSlug,
            esc_html__("WP Staging - Settings", "wp-staging"),
            esc_html__("Settings", "wp-staging"),
            "manage_options",
            "wpstg-settings",
            [$this, "getSettingsPage"]
        );

 
        add_submenu_page(
            $defaultPageSlug,
            esc_html__("WP Staging - System Info", "wp-staging"),
            esc_html__("System Info", "wp-staging"),
            "manage_options",
            "wpstg-tools",
            [$this, "getToolsPage"]
        );

        if (!defined('WPSTGPRO_VERSION')) {
 
            add_submenu_page(
                $defaultPageSlug,
                esc_html__("WP Staging - Welcome", "wp-staging"),
                esc_html__("Get WP Staging Pro", "wp-staging"),
                "manage_options",
                "wpstg-welcome",
                [$this, "getWelcomePage"]
            );
        }

        if (defined('WPSTGPRO_VERSION')) {
 
                add_submenu_page(
                    $defaultPageSlug,
                    esc_html__("WP Staging - Restore", "wp-staging"),
                    '',
                    "manage_options",
                    "wpstg-restorer",
                    [$this, "getRestorerPage"]
                );

 
                add_filter('submenu_file', function ($submenu_file) use ($defaultPageSlug) {
                    remove_submenu_page($defaultPageSlug, 'wpstg-restorer');
                });

 
            add_submenu_page(
                $defaultPageSlug,
                esc_html__("WP Staging - Licence", "wp-staging"),
                esc_html__("License", "wp-staging"),
                "manage_options",
                "wpstg-license",
                [$this, "getLicensePage"]
            );
        }
    }







    private function addBackupFailureBadge()
    {
        try {
            WPStaging::make(AdminMenuBadge::class)->maybeAddBadge();
        } catch (\Throwable $e) {
            debug_log('AdminMenuBadge::maybeAddBadge failed: ' . $e->getMessage());
        }
    }







    public function printRemoteSyncMenuBadgeStyle()
    {
        echo '<style>
            #adminmenu .wpstg-menu-pro-badge {
                display: inline-block;
                margin-left: 5px;
                padding: 1px 6px;
                border-radius: 9px;
                background: #2563eb;
                color: #fff;
                font-size: 10px;
                font-weight: 600;
                line-height: 1.6;
                letter-spacing: .3px;
            }
        </style>';
    }







    public function printRemoteSyncMenuBadgeScript()
    {
        echo '<script>
            document.querySelectorAll("#adminmenu .wpstg-menu-pro-badge").forEach(function (badge) {
                var link = badge.closest("a");
                if (link) {
                    link.target = "_blank";
                    link.rel = "noopener noreferrer";
                }
            });
        </script>';
    }




    public function getSettingsPage()
    {

        $license = $this->getLicenseStatus();

 
        $tabs = new Tabs(Hooks::applyFilters(self::FILTER_MAIN_SETTING_TABS, [
            "general" => __("General", "wp-staging"),
        ]));

        WPStaging::getInstance()
 
            ->set("tabs", $tabs)
 
            ->set("forms", new FormSettings($tabs));

        require_once "{$this->viewsPath}settings/main-settings.php";
    }




    public function getClonePage()
    {

        $license = $this->getLicenseStatus();

        $availableClones = get_option(Sites::STAGING_SITES_OPTION, []);

        $isStagingPage = true;
        $isBackupPage  = false;
        require_once "{$this->viewsPath}clone/index.php";
    }




    public function getBackupPage()
    {
        $license = $this->getLicenseStatus();

 
        $availableClones = get_option(Sites::STAGING_SITES_OPTION, []);

        $isBackupPage  = true;
        $isStagingPage = false;
        require_once "{$this->viewsPath}clone/index.php";
    }




    public function getWelcomePage()
    {
        if (defined('WPSTGPRO_VERSION')) {
            return;
        }

        require_once "{$this->viewsPath}welcome/welcome.php";
    }




    public function getJobHistoryPage()
    {
        $license = $this->getLicenseStatus();

        require_once "{$this->viewsPath}job-history/index.php";
    }




    public function getToolsPage()
    {
 
        $tabs = new Tabs([
            "system-info" => __("System Info", "wp-staging"),
        ]);

        WPStaging::getInstance()->set("tabs", $tabs);

        WPStaging::getInstance()->set("systemInfo", new SystemInfo());

        $license = $this->getLicenseStatus();

        require_once "{$this->viewsPath}tools/index.php";
    }





    public function getRestorerPage()
    {
        $license = $this->getLicenseStatus();

        require_once "{$this->viewsPath}pro/wpstg-restorer-ui.php";
    }







    public function downloadWpstgRestoreFile()
    {
        if (!defined('WPSTGPRO_VERSION') || !class_exists('WPStaging\Backend\Pro\WpstgRestoreDownloader', false)) {
            wp_die('Invalid access', 'WP Staging Restore', ['response' => 403, 'back_link' => true]);
        }

        $WpstgRestore = WPStaging::make('WPStaging\Backend\Pro\WpstgRestoreDownloader');
        $WpstgRestore->downloadFile();
    }





    public function downloadSystemInfoAndLogFiles()
    {
        if (!current_user_can("update_plugins")) {
            return;
        }

        $reportHandle = WPStaging::make(Report::class);
        $downloadFile = $reportHandle->getBundledLogs();
        if (empty($downloadFile)) {
            wp_die('Failed to get All Log Files', 'WP Staging', ['response' => 200, 'back_link' => true]);
        }

        $isZipFile = count($downloadFile) === 1 && substr($downloadFile[0], -4) === '.zip';

        nocache_headers();

        if ($isZipFile) {
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="wpstg-bundled-logs.zip"');
            readfile($downloadFile[0]); // phpcs:ignore
            $reportHandle->deleteBundledLogs();
            exit();
        }

        header('Content-Type: text/plain');
        header('Content-Disposition: attachment; filename="wpstg-bundled-logs.txt"');

        $separator = "\n\n" . str_repeat('-', 100) . "\n\n";

        foreach ($downloadFile as $logFile) {
            $header = $separator . 'Log File: ' . basename($logFile) . $separator;
            echo esc_html($header);
            readfile($logFile); // phpcs:ignore
        }

        $reportHandle->deleteBundledLogs();
        exit();
    }







    public function render($file, $vars = [])
    {
        $fullPath = $this->viewsPath . $file . ".php";
        $fullPath = wp_normalize_path($fullPath);

        if (!file_exists($fullPath) || !is_readable($fullPath)) {
            return "Can't render : {$fullPath} either file doesn't exist or can't read it";
        }

        $contents = @file_get_contents($fullPath);

 
        if (count($vars) > 0) {
            $vars = array_combine(
                array_map(function ($key) {
                    return "{{" . $key . "}}";
                }, array_keys($vars)),
                $vars
            );

            $contents = str_replace(array_keys($vars), array_values($vars), $contents);
        }

        return $contents;
    }




    private function isAuthenticated($nonce = Nonce::WPSTG_NONCE)
    {
        return $this->auth->isAuthenticatedRequest($nonce);
    }




    public function ajaxRestart()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $process = WPStaging::make(ProcessLock::class);
        $process->restart();
    }






    public function ajaxCloneScan()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

 
        $processLock = WPStaging::make(ProcessLock::class);
        $response    = $processLock->ajaxIsRunning();
        if ($response !== false) {
            echo json_encode($response);

            exit();
        }

        $siteInfo = WPStaging::make(SiteInfo::class);

        $db = WPStaging::make('wpdb');

 
        $scan = WPStaging::make(Scan::class);
        $scan->setGifLoaderPath($this->assets->getAssetsUrl('img/spinner.gif'));
        $scan->setInfoIcon($this->assets->getAssetsUrl('svg/info-outline.svg'));
        $scan->start();

 
        $options              = $scan->getOptions();
        $excludeUtils         = WPStaging::make(ExcludeFilter::class);
        $wpDefaultDirectories = WPStaging::make(WpDefaultDirectories::class);
        $isPro                = WPStaging::isPro();

        if ($isPro) {
            require_once "{$this->viewsPath}pro/clone/ajax/scan.php";
        } else {
            require_once "{$this->viewsPath}clone/ajax/scan.php";
        }

        wp_die();
    }




    public function ajaxFetchDirChildren()
    {
        if (!$this->isAuthenticated()) {
            wp_send_json(['success' => false]);
            return;
        }

        $isChecked    = isset($_POST['isChecked']) ? $this->sanitize->sanitizeBool($_POST['isChecked']) : false;
        $forceDefault = isset($_POST['forceDefault']) ? $this->sanitize->sanitizeBool($_POST['forceDefault']) : false;
        $path         = isset($_POST['dirPath']) ? $this->sanitize->sanitizePath($_POST['dirPath']) : "";
        $prefix       = isset($_POST['prefix']) ? $this->sanitize->sanitizePath($_POST['prefix']) : "";
        $basePath     = ABSPATH;
        if ($prefix === PathIdentifier::IDENTIFIER_WP_CONTENT) {
            $basePath = WP_CONTENT_DIR;
        }

        $path = trailingslashit($basePath) . $path;

 
        $resolvedPath = realpath($path);
        $resolvedBase = realpath($basePath);
        if ($resolvedPath === false || $resolvedBase === false) {
            wp_send_json(['success' => false]);
            return;
        }

        if (!$this->isResolvedPathInsideBase($resolvedPath, $resolvedBase)) {
            wp_send_json(['success' => false]);
            return;
        }

        $path = $resolvedPath;
        $scan = new Scan($path);
        $scan->setBasePath($basePath);
        $scan->setPathIdentifier($prefix);
        $scan->setGifLoaderPath($this->assets->getAssetsUrl('img/spinner.gif'));
        $scan->getDirectories($path);
        wp_send_json([
            "success"          => true,
            "directoryListing" => json_encode($scan->directoryListing($isChecked, $forceDefault)),
        ]);
    }









    private function isResolvedPathInsideBase(string $resolvedPath, string $resolvedBase): bool
    {
        if (strpos($resolvedBase, '\\') !== false) {
            $resolvedPath = wp_normalize_path($resolvedPath);
            $resolvedBase = wp_normalize_path($resolvedBase);
        }

        return $resolvedPath === $resolvedBase || strpos(trailingslashit($resolvedPath), trailingslashit($resolvedBase)) === 0;
    }




    public function ajaxCheckCloneDirectoryName()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

 
        $sitesHelper        = WPStaging::make(Sites::class);
        $cloneDirectoryName = isset($_POST["directoryName"]) ? $sitesHelper->sanitizeDirectoryName($_POST["directoryName"]) : '';

        if (strlen($cloneDirectoryName) < 1) {
            return;
        }

        $result = $sitesHelper->isCloneExists($cloneDirectoryName);
        if ($result === false) {
            wp_send_json(["status" => "success"]);
            return;
        }

        wp_send_json([
            "status"  => "failed",
            "message" => $result,
        ]);
    }




    public function ajaxUpdateProcess()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = WPStaging::make(Updating::class);

        if (!$cloning->save()) {
            wp_send_json(['success' => false, 'message' => $cloning->getErrorMessage() ?: 'Can not save clone data']);
        }

        $options = $cloning->getOptions();
        WPStaging::make(AnalyticsStagingUpdate::class)->enqueueStartEvent($options->jobIdentifier, $options);

        require_once "{$this->viewsPath}clone/ajax/update.php";

        wp_die();
    }




    public function ajaxResetProcess()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = WPStaging::make(Updating::class);
        $cloning->setMainJob(Job::RESET);
        if (!$cloning->save()) {
            wp_send_json(['success' => false, 'message' => $cloning->getErrorMessage() ?: 'Can not save clone data']);
        }

        $options = $cloning->getOptions();
        WPStaging::make(AnalyticsStagingReset::class)->enqueueStartEvent($options->jobIdentifier, $options);

        require_once "{$this->viewsPath}clone/ajax/update.php";
        wp_die();
    }




    public function ajaxStartClone()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

 
        $processLock = WPStaging::make(ProcessLock::class);
        $processLock->isRunning();

        $cloning = $this->getCloningJob();

        try {
            $isSaved = $cloning->save();
        } catch (\UnexpectedValueException $e) {
            $this->sendSubsiteUrlValidationError($e);
            return;
        }

        if (!$isSaved) {
            $message = $cloning->getErrorMessage();
            wp_send_json([
                'success' => false,
                'message' => $message !== '' ? $message : 'Can not save clone data',
            ]);

            wp_die();
        }

        require_once "{$this->viewsPath}clone/ajax/start.php";

        wp_die();
    }




    public function ajaxCloneDatabase()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            wp_send_json_error(null, 401);
            return;
        }

        $cloning = $this->getCloningJob();
        wp_send_json($cloning->start());
    }




    public function ajaxPrepareDirectories()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = $this->getCloningJob();
        wp_send_json($cloning->start());
    }




    public function ajaxCopyFiles()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = $this->getCloningJob();
        wp_send_json($cloning->start());
    }




    public function ajaxReplaceData()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = $this->getCloningJob();
        wp_send_json($cloning->start());
    }




    public function ajaxFinish()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $cloning = $this->getCloningJob();
        wp_send_json($cloning->start());
    }




    public function ajaxCancelClone()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            wp_send_json_error(null, 401);
            return;
        }

        $cancel = WPStaging::make(Cancel::class);
        wp_send_json($cancel->start());
    }




    public function ajaxCancelUpdate()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            wp_send_json_error(null, 401);
            return;
        }

        $cancelUpdate = WPStaging::make(CancelUpdate::class);
        wp_send_json($cancelUpdate->start());
    }






    public function ajaxHideRating()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        if (update_option("wpstg_rating", "no") !== false) {
            wp_send_json(true);
        }

        wp_send_json(null);
    }











    public function ajaxHideLaterRating()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        $snoozeCount = (int)get_option('wpstg_rating_snooze_count', 0) + 1;
        update_option('wpstg_rating_snooze_count', $snoozeCount);

        $days = 180;
        if ($snoozeCount <= 1) {
            $days = 14;
        } elseif ($snoozeCount === 2) {
            $days = 30;
        }

        $date = date('Y-m-d', strtotime(date('Y-m-d') . ' + ' . $days . ' days'));
        if (update_option('wpstg_rating', $date) !== false) {
            wp_send_json(true);
        }

        wp_send_json(false);
    }




    public function ajaxHideBeta()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        wp_send_json(update_option("wpstg_beta", "no"));
    }




    public function ajaxDismissNotice()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

 
        if (!isset($_POST['wpstg_notice'])) {
            wp_send_json(null);
            return;
        }

 
        $dismissNotice = WPStaging::make(DismissNotice::class);
        $dismissNotice->dismiss($this->sanitize->sanitizeString($_POST['wpstg_notice']));
    }




    public function ajaxLogs()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        $logs = WPStaging::make(Logs::class);
        wp_send_json($logs->start());
    }







    public function ajaxPushScan()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return false;
        }

        if (!class_exists('WPStaging\Backend\Pro\Modules\Jobs\Scan')) {
            return false;
        }

 
        $scan = WPStaging::make(ScanProModule::class);

        $scan->start();

 
        $options = $scan->getOptions();

 
        $utilsMath = WPStaging::make(Math::class);

        require_once "{$this->viewsPath}pro/scan.php";

        wp_die();
    }




    public function ajaxPushTables()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return false;
        }

        if (!class_exists('WPStaging\Backend\Pro\Modules\Jobs\Scan')) {
            return false;
        }

 
        $scan = WPStaging::make(ScanProModule::class);
        $scan->loadStagingDBTables($onlyLoadStagingPrefixTables = false);
        $scan->start();
        $options = $scan->getOptions();

        $includedTables              = isset($_POST['includedTables']) ? $this->sanitize->sanitizeString($_POST['includedTables']) : '';
        $excludedTables              = isset($_POST['excludedTables']) ? $this->sanitize->sanitizeString($_POST['excludedTables']) : '';
        $selectedTablesWithoutPrefix = isset($_POST['selectedTablesWithoutPrefix']) ? $this->sanitize->sanitizeString($_POST['selectedTablesWithoutPrefix']) : '';
        $selectedTables              = new SelectedTables($includedTables, $excludedTables, $selectedTablesWithoutPrefix);
        $selectedTables->setDatabaseInfo($options->databaseServer, $options->databaseUser, $options->databasePassword, $options->databaseDatabase, empty($options->databasePrefix) ? $options->prefix : $options->databasePrefix, $options->databaseSsl);
        $tables = $selectedTables->getSelectedTables($options->networkClone);

        $templateEngine = WPStaging::make(TemplateEngine::class);

        echo json_encode([
            'success' => true,
            "content" => $templateEngine->render("pro/selections/tables.php", [
                'isNetworkClone' => $scan->isNetworkClone(),
                'options'        => $options,
                'showAll'        => true,
                'selected'       => $tables,
            ]),
        ]);

        exit();
    }




    public function ajaxPushProcessing()
    {
        if (!$this->isAuthenticated()) {
            wp_send_json_error(null, 401);
            return false;
        }

        if (!class_exists('WPStaging\Backend\Pro\Modules\Jobs\Processing')) {
            return false;
        }

 
        try {
            $response = WPStaging::make(Processing::class)->start();
        } catch (ProcessLockedException $e) {
            wp_send_json_error($e->getMessage(), $e->getCode());

            return false;
        } catch (\UnexpectedValueException $e) {
            $this->sendSubsiteUrlValidationError($e);

            return false;
        }

        wp_send_json($response);

        return false;
    }




    private function sendSubsiteUrlValidationError(\UnexpectedValueException $exception)
    {
        wp_send_json([
            'success' => false,
            'error'   => true,
            'message' => $exception->getMessage(),
        ]);
    }




    public function getLicensePage()
    {
        $licensing = WPStaging::make(Licensing::class);
        $license   = $licensing->getLicenseStatus();
        if ($licensing->siteInheritsNetworkLicense()) {
            require_once "{$this->viewsPath}pro/licensing-network.php";
            return;
        }

        $licenseEntitlements      = $licensing->getEntitlements();
        $manualActivationUrl      = $licensing->buildManualActivationBaseUrl();
        $manualActivationNonce    = $licensing->generateActivationNonce();
        $manualActivationSiteUrl  = home_url();
        $manualActivationItemName = Licensing::WPSTG_ITEM_NAME;

        require_once "{$this->viewsPath}pro/licensing.php";
    }




    public function getTempLoginsPage()
    {
        Hooks::applyFilters(Administrator::FILTER_MAIN_SETTING_TABS, [
            "temporary-logins" => __("Temporary Logins", "wp-staging"),
        ]);
    }





    public function ajaxSendReport($args = [])
    {
        if (!$this->isAuthenticated()) {
            return;
        }

 
        if (empty($args)) {
            $args = stripslashes_deep($_POST);
        }

 
        $emailRecipient = '';
        if (isset($args['wpstg_email'])) {
            $emailRecipient = $this->sanitize->sanitizeEmail($args['wpstg_email']);
        }

 
        $providerName = '';
        if (!empty($args['wpstg_provider'])) {
            $providerName = $this->sanitize->sanitizeString($args['wpstg_provider']);
        }

 
        $messageBody = '';
        if (!empty($args['wpstg_message'])) {
            $messageBody = $this->sanitize->sanitizeString($args['wpstg_message']);
        }

 
        $sendLogFiles = false;
        if (isset($args['wpstg_syslog'])) {
            $sendLogFiles = $this->sanitize->sanitizeBool($args['wpstg_syslog']);
        }

 
        $termsAccepted = false;
        if (isset($args['wpstg_terms'])) {
            $termsAccepted = $this->sanitize->sanitizeBool($args['wpstg_terms']);
        }

 
        $forceSend = isset($_POST['wpstg_force_send']) && $this->sanitize->sanitizeBool($_POST['wpstg_force_send']);

        $report = WPStaging::make(Report::class);
        $errors = $report->send($emailRecipient, $messageBody, $termsAccepted, $sendLogFiles, $providerName, $forceSend);

        echo json_encode(['errors' => $errors]);
        exit;
    }






    public function ajaxModalError()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $type = isset($_POST['type']) ? $this->sanitize->sanitizeString($_POST['type']) : null;
        if ($type === 'processLock') {
            $process = WPStaging::make(ProcessLock::class);
            $process->restart();

            exit();
        }
    }




    public function ajaxCloneExcludesSettings()
    {
        if (!$this->auth->isAuthenticatedStagingRequest()) {
            return;
        }

        $processLock = WPStaging::make(ProcessLock::class);
        $response    = $processLock->ajaxIsRunning();
        if ($response !== false) {
            echo json_encode($response);

            exit();
        }

        $templateEngine = WPStaging::make(TemplateEngine::class);

 
        $scan = WPStaging::make(Scan::class);
        $scan->setGifLoaderPath($this->assets->getAssetsUrl('img/spinner.gif'));
        $scan->start();

        echo json_encode([
            'success' => true,
            "html"    => $templateEngine->render("clone/ajax/exclude-settings.php", [
                'scan'         => $scan,
                'options'      => $scan->getOptions(),
                'excludeUtils' => WPStaging::make(ExcludeFilter::class),
            ]),
        ]);

        exit();
    }




    public function ajaxEnableStagingCloning()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        if ($this->siteInfo->enableStagingSiteCloning()) {
            echo json_encode(['success' => 'true']);
            exit();
        }

        echo json_encode(['success' => 'false', 'message' => __('Unable to enable cloning in the staging site', 'wp-staging')]);
        exit();
    }




    public function ajaxRestoreSettings()
    {
        if (!$this->isAuthenticated()) {
            return;
        }

        WPStaging::make(SettingsService::class)->restoreDefaults();
    }




    public function removeOldUploadsBackup()
    {
        $backup = new BackupUploadsDir(null);
        $backup->removeUploadsBackup();
    }





    protected function isPro()
    {
        if (!defined("WPSTGPRO_VERSION")) {
            return false;
        }

        return true;
    }




    private function getCloningJob(): Cloning
    {
        return WPStaging::make(CloningJobProvider::class)->getCloningJob();
    }






    private function isPluginsPage()
    {
        global $pagenow;
        return ($pagenow === 'plugins.php');
    }
}
