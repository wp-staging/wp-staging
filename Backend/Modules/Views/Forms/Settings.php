<?php

namespace WPStaging\Backend\Modules\Views\Forms;

use WPStaging\Core\Forms\Elements\Color;
use WPStaging\Core\Forms\Elements\Numerical;
use WPStaging\Core\Forms\Elements\Password;
use WPStaging\Core\Forms\Elements\Select;
use WPStaging\Core\Forms\Elements\SelectMultiple;
use WPStaging\Core\Forms\Elements\Text;
use WPStaging\Core\Forms\Elements\Toggle;
use WPStaging\Core\Forms\Form;
use WPStaging\Core\DTO\Settings as SettingsDTO;
use WPStaging\Backend\Modules\Views\Tabs\Tabs;
use WPStaging\Backend\Optimizer\Optimizer;
use WPStaging\Framework\Assets\Assets;
use WPStaging\Framework\BackgroundProcessing\Queue;
use WPStaging\Framework\Facades\DataEncryption;
















class Settings
{




    private $form = [];




    private $tabs;





    public function __construct($tabs)
    {
        $this->tabs = $tabs;

        foreach ($this->tabs->get() as $id => $name) {
            if (!method_exists($this, $id)) {
                continue;
            }

            $this->{$id}();
        }
    }

    private function general()
    {
        $this->form["general"] = new Form();

        $settings = (object)get_option("wpstg_settings", []);

 
        $element = new Numerical(
            "wpstg_settings[queryLimit]",
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 999999,
                "min"   => 0,
            ]
        );

        $this->form["general"]->add(
            $element->setLabel(__("DB Copy Query Limit", "wp-staging"))
            ->setDefault(isset($settings->queryLimit) ? $settings->queryLimit : 10000),
            'wpstg-settings-query-limit'
        );
 
        $element = new Numerical(
            "wpstg_settings[querySRLimit]",
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 999999,
                "min"   => 1,
            ]
        );

        $this->form["general"]->add(
            $element->setLabel(__("DB Search & Replace Limit", "wp-staging"))
            ->setDefault(isset($settings->querySRLimit) ? $settings->querySRLimit : 5000),
            'wpstg-settings-query-sr-limit'
        );

        $options = ['1' => '1', '10' => '10', '50' => '50', '250' => '250', '500' => '500', '1000' => '1000'];
 
        $element = new Select(
            "wpstg_settings[fileLimit]",
            $options,
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 999999,
                "min"   => 0,
            ]
        );

        $defaultFileLimit = (defined('WPSTG_IS_DEV') && WPSTG_IS_DEV || defined('WPSTG_TEST') && WPSTG_TEST) ? 500 : 50;

        $this->form["general"]->add(
            $element->setLabel(__("File Copy Limit", "wp-staging"))
            ->setDefault(isset($settings->fileLimit) ? $settings->fileLimit : $defaultFileLimit),
            'wpstg-settings-file-limit'
        );


 
        $element = new Numerical(
            "wpstg_settings[maxFileSize]",
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 999999,
                "min"   => 0,
            ]
        );

        $this->form["general"]->add(
            $element->setLabel(__("Maximum File Size (MB)", "wp-staging"))
            ->setDefault(isset($settings->maxFileSize) ? $settings->maxFileSize : 8),
            'wpstg-settings-max-file-size'
        );

 
        $element = new Numerical(
            "wpstg_settings[batchSize]",
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 999999,
                "min"   => 0,
            ]
        );

        $this->form["general"]->add(
            $element->setLabel(__("File Copy Batch Size", "wp-staging"))
            ->setDefault(isset($settings->batchSize) ? $settings->batchSize : 2),
            'wpstg-settings-batch-size'
        );

 
        $element = new Select(
            "wpstg_settings[cpuLoad]",
            [
                "high"   => __("High", "wp-staging"),
                "medium" => __("Medium", "wp-staging"),
                "low"    => __("Low", "wp-staging"),
            ]
        );

        $defaultCpuPriority = SettingsDTO::getDefaultCpuLoad();

        $this->form["general"]->add(
            $element->setLabel(__("CPU Load Priority", "wp-staging"))
            ->setDefault(isset($settings->cpuLoad) ? $settings->cpuLoad : $defaultCpuPriority),
            'wpstg-settings-cpu-load'
        );

 
        $element = new Numerical(
            "wpstg_settings[delayRequests]",
            [
                "class" => "medium-text",
                "step"  => 1,
                "max"   => 5,
                "min"   => 0,
            ]
        );

        $this->form["general"]->add(
            $element->setLabel(__("Delay Between Requests", "wp-staging"))
            ->setDefault((isset($settings->delayRequests)) ? $settings->delayRequests : 0),
            'wpstg-settings-delay-requests'
        );


 
        $element = new Toggle(
            "wpstg_settings[optimizer]",
            ['1' => ""]
        );

 
        $isOptimizerOn = isset($settings->optimizer) ? $settings->optimizer : null;
        if (get_option(Optimizer::OPTION_OPTIMIZER_DISABLED_AFTER_FATAL) === '1') {
            $isOptimizerOn = null;
        }

        $this->form["general"]->add(
            $element->setLabel(__("Optimizer", "wp-staging"))
            ->setDefault($isOptimizerOn),
            'wpstg-settings-optimizer'
        );


 
        if (!defined('WPSTGPRO_VERSION')) {
            $element = new Toggle(
                "wpstg_settings[disableAdminLogin]",
                ['1' => '']
            );

            $this->form["general"]->add(
                $element->setLabel(__("Disable admin authorization", "wp-staging"))
                ->setDefault((isset($settings->disableAdminLogin)) ? $settings->disableAdminLogin : null),
                'wpstg-settings-disable-admin-login'
            );
        }

 
        if (defined('WPSTGPRO_VERSION')) {
            $element = new Select(
                "wpstg_settings[keepPermalinks]",
                [
                    SettingsDTO::PERMALINKS_AUTOMATIC         => __("Automatic", "wp-staging"),
                    SettingsDTO::PERMALINKS_SAME_AS_LIVE_SITE => __("Same as live site", "wp-staging"),
                    SettingsDTO::PERMALINKS_PLAIN             => __("Plain", "wp-staging"),
                ]
            );

            $this->form["general"]->add(
                $element->setLabel(__("Staging Site Permalinks", "wp-staging"))
                ->setDefault((isset($settings->keepPermalinks)) ? $settings->keepPermalinks : SettingsDTO::PERMALINKS_AUTOMATIC),
                'wpstg-settings-keep-permalinks'
            );

            $element = new Toggle(
                "wpstg_settings[recordJobHistory]",
                ['1' => '']
            );

            $this->form["general"]->add(
                $element->setLabel(__("Record Job History", "wp-staging"))
                ->setDefault((new SettingsDTO())->isJobHistoryRecordingEnabled() ? '1' : null),
                'wpstg-settings-record-job-history'
            );
        }

 
        $element = new Toggle(
            "wpstg_settings[debugMode]",
            ['1' => '']
        );

        $this->form["general"]->add(
            $element->setLabel(__("Debug Mode", "wp-staging"))
            ->setDefault((isset($settings->debugMode)) ? $settings->debugMode : null),
            'wpstg-settings-debug-mode'
        );

 
        $element = new Toggle(
            "wpstg_settings[unInstallOnDelete]",
            ['1' => '']
        );

        $this->form["general"]->add(
            $element->setLabel(__("Remove Data on Uninstall?", "wp-staging"))
            ->setDefault((isset($settings->unInstallOnDelete)) ? $settings->unInstallOnDelete : null),
            'wpstg-settings-uninstall-on-delete'
        );

 
        if (defined('WPSTGPRO_VERSION')) {
            $element = new SelectMultiple('wpstg_settings[userRoles][]', $this->getUserRoles());
            $this->form["general"]->add(
                $element->setLabel(__("Access Permissions", "wp-staging"))
                ->setDefault((isset($settings->userRoles)) ? $settings->userRoles : 'administrator'),
                'wpstg-settings-access-permissions'
            );

            $usersWithStagingAccess = new Text('wpstg_settings[usersWithStagingAccess]', []);
            $this->form["general"]->add(
                $usersWithStagingAccess->setLabel(__("Users With Staging Access", "wp-staging"))
                ->setDefault(isset($settings->usersWithStagingAccess) ? $settings->usersWithStagingAccess : ''),
                'wpstg-settings-users-with-staging-access'
            );

            $ipsWithStagingAccess = new Text('wpstg_settings[ipsWithStagingAccess]', []);
            $this->form["general"]->add(
                $ipsWithStagingAccess->setLabel(__("IP Addresses to Bypass the Login Form", "wp-staging"))
                ->setDefault(isset($settings->ipsWithStagingAccess) ? $settings->ipsWithStagingAccess : ''),
                'wpstg-settings-ips-with-staging-access'
            );
        }

        $element = new Color(
            "wpstg_settings[adminBarColor]",
            []
        );

        $this->form["general"]->add(
            $element->setLabel(__("Admin Bar Background Color", "wp-staging"))
            ->setDefault((isset($settings->adminBarColor)) ? $settings->adminBarColor : Assets::DEFAULT_ADMIN_BAR_BG),
            'wpstg-settings-admin-bar-color'
        );

 
        if (defined('WPSTGPRO_VERSION')) {
            $element = new Toggle(
                "wpstg_settings[enableCompression]",
                ['1' => '']
            );

            $this->form["general"]->add(
                $element->setLabel(__("Compress Backups", "wp-staging"))
                ->setDefault((isset($settings->enableCompression)) ? $settings->enableCompression : null),
                'wpstg-settings-enable-compression'
            );
        }

        $element = new Toggle(
            "wpstg_settings[enableBackupBeforeUpdate]",
            ['1' => '']
        );

        $this->form["general"]->add(
            $element->setLabel(__("Plugin Update Protection", "wp-staging"))
            ->setDefault((isset($settings->enableBackupBeforeUpdate)) ? $settings->enableBackupBeforeUpdate : '1'),
            'wpstg-settings-enable-backup-before-update'
        );

 
        $httpAuthCredentials = get_option(Queue::OPTION_HTTP_AUTH_CREDENTIALS, []);

        $element = new Text('wpstg_settings[httpAuthUsername]', []);
        $this->form['general']->add(
            $element->setLabel(__('Username', 'wp-staging'))
                ->setDefault(!empty($httpAuthCredentials['username']) ? $httpAuthCredentials['username'] : ''),
            'wpstg-settings-http-auth-username'
        );

        $password = !empty($httpAuthCredentials['password']) ? DataEncryption::decrypt($httpAuthCredentials['password']) : '';

 
        $element = new Password('wpstg_settings[httpAuthPassword]', ['autocomplete' => 'new-password']);
        $this->form['general']->add(
            $element->setLabel(__('Password', 'wp-staging'))
                ->setDefault($password),
            'wpstg-settings-http-auth-password'
        );
    }





    private function getUserRoles()
    {
        $userRoles = [];
        foreach (get_editable_roles() as $key => $value) {
            $userRoles[$key] = $key;
        }

        return array_merge(['all' => __('Allow access from all visitors', 'wp-staging')], $userRoles);
    }





    public function get($name = null)
    {
        return ($name === null) ? $this->form : $this->form[$name];
    }
}
