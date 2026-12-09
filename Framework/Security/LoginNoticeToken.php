<?php

namespace WPStaging\Framework\Security;




class LoginNoticeToken
{
    const COOKIE_NAME = 'wpstg_login_token';

    const TRANSIENT_PREFIX = 'wpstg_login_token_';

    const TTL_SECONDS = 120;




    public function mint(): string
    {
        $token = wp_generate_password(32, false);

        set_transient(self::TRANSIENT_PREFIX . hash('sha256', $token), 1, self::TTL_SECONDS);
        $this->sendCookie($token, time() + self::TTL_SECONDS);

        return $token;
    }




    public function consume(): bool
    {
        if (empty($_COOKIE[self::COOKIE_NAME])) {
            return false;
        }

        $transientKey = self::TRANSIENT_PREFIX . hash('sha256', sanitize_text_field($_COOKIE[self::COOKIE_NAME]));
        $this->sendCookie('', time() - 3600);

 
        return get_transient($transientKey) !== false && delete_transient($transientKey);
    }








    private function sendCookie(string $value, int $expires)
    {
        $paths  = array_unique([
            (defined('COOKIEPATH') && COOKIEPATH) ? COOKIEPATH : '/',
            (defined('SITECOOKIEPATH') && SITECOOKIEPATH) ? SITECOOKIEPATH : '/',
        ]);
        $domain = defined('COOKIE_DOMAIN') && COOKIE_DOMAIN ? COOKIE_DOMAIN : '';

        if (!headers_sent()) {
            foreach ($paths as $path) {
                setcookie(self::COOKIE_NAME, $value, $expires, $path, $domain, is_ssl(), true);
            }
        }

        if ($value === '') {
            unset($_COOKIE[self::COOKIE_NAME]);
            return;
        }

        $_COOKIE[self::COOKIE_NAME] = $value;
    }
}
