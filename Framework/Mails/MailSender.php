<?php

namespace WPStaging\Framework\Mails;

use WPStaging\Notifications\Notifications;
use WPStaging\Framework\Facades\Sanitize;
use WPStaging\Framework\Network\HttpBasicAuth;

use function WPStaging\functions\debug_log;







class MailSender
{
    use HttpBasicAuth;




    const TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN = 'wpstg_email_notification_access_token';





    const ACCESS_TOKEN_LIFETIME_IN_SECONDS = 30;




    protected $notifications;




    protected $attachments;




    protected $recipient;




    protected $replyTo;




    protected $addFooter;




    protected $sanitize;




    private $accessToken = '';




    private $isLastRequestAnswered = false;





    public function __construct(Notifications $notifications, Sanitize $sanitize)
    {
        $this->notifications = $notifications;
        $this->attachments   = [];
        $this->recipient     = get_option(Notifications::OPTION_BACKUP_SCHEDULE_REPORT_EMAIL);
        $this->replyTo       = '';
        $this->addFooter     = false;
        $this->sanitize      = $sanitize;
    }





    public function setAttachments(array $attachments)
    {
        $this->attachments = $attachments;
    }





    public function setRecipient(string $recipient)
    {
        $this->recipient = $recipient;
    }





    public function setReplyTo(string $replyTo)
    {
        $this->replyTo = $replyTo;
    }





    public function setAddFooter(bool $addFooter)
    {
        $this->addFooter = $addFooter;
    }









    public function sendRequestForEmailNotification(string $subject, string $body, array $details = []): bool
    {
        if (empty($subject) || empty($body)) {
            debug_log('Email subject or body is empty', 'error');
            return false;
        }

        $this->forgetAccessTokenCachedByThisRequest();
        $this->isLastRequestAnswered = false;
        $this->accessToken           = wp_generate_password(64, false);
        set_transient(self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN, $this->accessToken, self::ACCESS_TOKEN_LIFETIME_IN_SECONDS);

        $attachments = $this->prepareAttachments();
        $headers     = $this->getHttpAuthHeaders();

        $response = wp_remote_post(
            admin_url('admin-ajax.php'),
            [
                'timeout'   => 15,
                'sslverify' => $this->shouldVerifySslForHttpAuthHeaders($headers),
                'headers'   => $headers,
                'body'      => [
                    'action'       => 'wpstg_send_mail_notification',
                    'wpstg_action' => 'bypass_optimizer',
                    'access_token' => $this->accessToken,
                    'subject'      => $subject,
                    'body'         => $body,
                    'recipient'    => $this->recipient,
                    'reply_to'     => $this->replyTo,
                    'attachments'  => implode(',', $attachments),
                    'footer'       => $this->addFooter,
                    'details'      => $details,
                ],
            ]
        );

        if (is_wp_error($response)) {
            debug_log($response->get_error_message(), 'error');
            return false;
        }

        if (wp_remote_retrieve_response_code($response) !== 200) {
            debug_log('Failed to send email notification', 'error');
            return false;
        }

        $responseBody = wp_remote_retrieve_body($response);
        if (empty($responseBody)) {
            debug_log('Empty response body', 'error');
            return false;
        }

        $responseBody                = json_decode($responseBody, true);
        $this->isLastRequestAnswered = is_array($responseBody) && array_key_exists('success', $responseBody);
        if (empty($responseBody['success'])) {
            return false;
        }

        return $responseBody['success'];
    }










    public function sendEmailNotification(string $subject, string $body): bool
    {
        if (empty($subject) || empty($body)) {
            return false;
        }

        if (!empty($GLOBALS['wpstgOptimizerEngaged'])) {
            if ($this->sendRequestForEmailNotification($subject, $body)) {
                return true;
            }

            if (!$this->reclaimLastRequest()) {
                return !$this->isLastRequestAnswered;
            }
        }

        if (get_option(Notifications::OPTION_SEND_EMAIL_AS_HTML, false) === 'true') {
            return $this->notifications->sendEmailAsHTML($this->recipient, $subject, $body, '', [], [], $this->replyTo);
        }

        return $this->notifications->sendEmail($this->recipient, $subject, $body, '', [], $this->addFooter, $this->replyTo);
    }







    private function reclaimLastRequest(): bool
    {
        return $this->accessToken !== '' && delete_transient(self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN);
    }






    public function ajaxSendEmailNotification()
    {
        $accessToken = isset($_POST['access_token']) ? sanitize_text_field($_POST['access_token']) : '';
        if (empty($accessToken) || get_transient(self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN) !== $accessToken) {
            debug_log('Invalid/Missing access token', 'error');
            wp_send_json_error();
        }

        $isHtml  = get_option(Notifications::OPTION_SEND_EMAIL_AS_HTML, false) === 'true';
        $subject = isset($_POST['subject']) ? sanitize_text_field(wp_unslash($_POST['subject'])) : '';
        $footer  = isset($_POST['footer']) ? (bool)$_POST['footer'] : true;
        $details = isset($_POST['details']) ? $this->sanitize->sanitizeArray(wp_unslash($_POST['details'])) : [];
        $body    = isset($_POST['body']) ? wp_kses_post(wp_unslash($_POST['body'])) : '';
        if (empty($subject) || empty($body)) {
            debug_log('Email subject or body is empty', 'error');
            wp_send_json_error();
        }

        $recipient = isset($_POST['recipient']) ? sanitize_email(wp_unslash($_POST['recipient'])) : '';
        if (empty($recipient) || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            debug_log('Report email is not set or invalid', 'error');
            wp_send_json_error();
        }

        if (!delete_transient(self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN)) {
            debug_log('The email notification was already taken back by its sender', 'error');
            wp_send_json_error();
        }

        $attachments = $this->getPreparedAttachments();
        $replyTo     = isset($_POST['reply_to']) ? sanitize_email(wp_unslash($_POST['reply_to'])) : '';
        $result      = false;
        try {
            if ($isHtml) {
                $result = $this->notifications->sendEmailAsHTML($recipient, $subject, $body, '', $details, $attachments, $replyTo);
            } else {
                $result = $this->notifications->sendEmail($recipient, $subject, $body, '', $attachments, $footer, $replyTo);
            }

            $this->cleanupAttachments($attachments);

            if (!$result) {
                wp_send_json_error();
            }
        } catch (\Exception $error) {
            debug_log($error->getMessage(), 'error');
            wp_send_json_error();
        }

        wp_send_json_success();
    }







    private function forgetAccessTokenCachedByThisRequest()
    {
        wp_cache_delete('_transient_' . self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN, 'options');
        wp_cache_delete('_transient_timeout_' . self::TRANSIENT_EMAIL_NOTIFICATION_ACCESS_TOKEN, 'options');
    }

    private function prepareAttachments(): array
    {
        $attachments = [];
        foreach ($this->attachments as $attachment) {
            if (!file_exists($attachment)) {
                continue;
            }

            $attachments[] = $attachment;
        }

        return $attachments;
    }

    private function getPreparedAttachments(): array
    {
        $attachments = isset($_POST['attachments']) ? sanitize_text_field(wp_unslash($_POST['attachments'])) : '';
        if (empty($attachments)) {
            return [];
        }

        $this->attachments = explode(',', $attachments);
        $attachments = [];
        foreach ($this->attachments as $attachment) {
            if (!file_exists($attachment)) {
                continue;
            }

            $attachments[] = $attachment;
        }

        return $attachments;
    }





    private function cleanupAttachments(array $attachments)
    {
        foreach ($attachments as $attachment) {
            if (file_exists($attachment)) {
                unlink($attachment);
            }
        }
    }
}
