<?php

use WPStaging\Staging\Renderer\SetupRenderer;

if (!defined("WPINC")) {
    die();
}

/**
 * The restore dialog of an encrypted backup before its password is verified: nothing about its contents, sites or
 * sizes, only its masked file name and the password field.
 *
 * @var string $maskedBackupFileName
 * @var bool $isPasswordWrong
 *
 * This file is called from WPStaging\Backup\Ajax\FileInfo.
 */

$renderer = new SetupRenderer();
?>
<div
    id="wpstg-confirm-backup-restore-wrapper"
    class="wpstg-restore-setup-modal wpstg-restore-setup-modal--locked wpstg-staging-setup-modal wpstg-text-left"
    role="dialog"
    aria-modal="true"
    aria-labelledby="wpstg-restore-modal-title"
>
    <button type="button" class="wpstg-restore-modal-close wpstg-staging-modal-close" data-action="close-modal" aria-label="<?php esc_attr_e('Close', 'wp-staging'); ?>">
        <?php $renderer->icon('close'); ?>
    </button>

    <header class="wpstg-restore-setup-modal__header wpstg-staging-setup-modal__header">
        <span class="wpstg-restore-header-badge" aria-hidden="true"><?php $renderer->icon('lock', 'wpstg-h-5 wpstg-w-5'); ?></span>
        <div class="wpstg-min-w-0 wpstg-flex-1">
            <h1 id="wpstg-restore-modal-title" class="wpstg-restore-header-title"><?php esc_html_e('This backup is encrypted', 'wp-staging'); ?></h1>
            <p class="wpstg-restore-header-subtitle"><?php echo esc_html($maskedBackupFileName); ?></p>
        </div>
    </header>

    <div class="wpstg-restore-setup-modal__body wpstg-staging-setup-modal__body">
        <main class="wpstg-restore-setup-modal__main wpstg-staging-setup-modal__main">
            <section>
                <p class="wpstg-m-0"><?php esc_html_e('Its contents, source site and size stay hidden until you enter the password that was set when it was created.', 'wp-staging'); ?></p>
            </section>
            <section>
                <label for="wpstg-restore-unlock-password" class="wpstg-form-label"><?php esc_html_e('Backup Password', 'wp-staging'); ?></label>
                <div class="wpstg-password-toggle-wrapper">
                    <input id="wpstg-restore-unlock-password" type="password" class="wpstg-input wpstg-input-md !wpstg-w-full !wpstg-max-w-full" autocomplete="off" aria-describedby="wpstg-restore-unlock-error">
                    <?php require WPSTG_VIEWS_DIR . '_main/partials/password-toggle-button.php'; ?>
                </div>
                <p id="wpstg-restore-unlock-error" class="wpstg-m-0 wpstg-mt-2 wpstg-text-sm wpstg-text-red-600 dark:wpstg-text-red-400" role="alert" data-empty-password-message="<?php esc_attr_e('Please enter the password for this encrypted backup.', 'wp-staging'); ?>" <?php echo $isPasswordWrong ? '' : 'hidden'; ?>><?php esc_html_e('The backup encryption password is incorrect.', 'wp-staging'); ?></p>
            </section>
        </main>
    </div>

    <footer class="wpstg-restore-setup-modal__footer wpstg-staging-setup-modal__footer">
        <div class="wpstg-restore-footer-actions wpstg-ml-auto">
            <button type="button" class="wpstg-restore-modal-cancel wpstg-btn wpstg-btn-md wpstg-h-11 wpstg-rounded-lg wpstg-py-0 wpstg-leading-none wpstg-btn-secondary wpstg-px-5" data-action="close-modal"><?php esc_html_e('Cancel', 'wp-staging'); ?></button>
            <button type="button" class="wpstg-setup-cta wpstg-setup-cta--blue" id="wpstg-restore-unlock-btn" data-action="unlock-backup">
                <?php $renderer->icon('lock', 'wpstg-h-4 wpstg-w-4', 2.2); ?><?php esc_html_e('Unlock', 'wp-staging'); ?>
            </button>
        </div>
    </footer>
</div>
