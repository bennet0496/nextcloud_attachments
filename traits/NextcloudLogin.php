<?php
/*
 * Copyright (c) 2024 Bennet Becker <dev@bennet.cc>
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */


namespace NextcloudAttachments;

use GuzzleHttp\Exception\GuzzleException;

trait NextcloudLogin {
    /**
     * Action to check nextcloud login status
     * @return void
     */
    public function check_login(): void
    {
        $this->rcmail->output->command('plugin.nextcloud_login_result', $this->login_status());
    }

    /**
     * Action to start nextcloud login process
     * @return void
     */
    public function login(): void
    {
        $server = $this->rcmail->config->get(__("server"));

        if (empty($server)) {
            return;
        }

        if (!$this->user_login_allowed()) {
            $this->rcmail->output->command('plugin.nextcloud_login', ['status' => null]);
            return;
        }

        //start login flow
        try {
            $res = $this->client->post($server . "/index.php/login/v2");

            $body = $res->getBody()->getContents();
            $data = json_decode($body, true);

            if ($res->getStatusCode() !== 200) {
                self::log($this->rcmail->get_user_name() . " login check request failed: " . print_r($data, true));
                $this->rcmail->output->command('plugin.nextcloud_login', [
                    'status' => null, "message" => $res->getReasonPhrase(), "response" => $data]);
                return;
            }

            //save poll endpoint and token to session
            $_SESSION['plugins']['nextcloud_attachments']['login'] = $data['poll'];

            $this->rcmail->output->command('plugin.nextcloud_login', ['status' => "ok", "url" => $data["login"]]);
        } catch (GuzzleException $e) {
            self::log_exception($this->rcmail->get_user_name() . " login request failed", $e);
            $this->rcmail->output->command('plugin.nextcloud_login', ['status' => null]);
        }
    }

    private function login_status(bool $allow_fallback = true): array
    {
        //Cached Result
        if (!empty($_SESSION['plugins']['nextcloud_attachments']['login']['login_result'])) {
            return $_SESSION['plugins']['nextcloud_attachments']['login']['login_result'];
        }

        $server = $this->rcmail->config->get(__("server"));

        //missing config
        if (empty($server) || empty($this->resolve_username())) {
            return ['status' => null];
        }

        $source = $this->credential_source();

        //no own app password, no global account, and mail passwords are determined to not work regardless
        if ($source === null) {
            return ['status' => $this->user_login_allowed() ? 'login_required' : null];
        }

        $creds = $this->get_credentials();

        //test webdav login
        try {
            $res = $this->client->request("PROPFIND", $this->dav_files_uri($creds['user']), ['auth' => [$creds["user"], $creds["password"]]]);
            $scode = $res->getStatusCode();
            if ($source == "global" && ($scode == 401 || $scode == 404)) {
                //misconfigured global account. let users connect their own account instead, if they may.
                //the result is cached, so a wrong password doesn't trip Nextcloud's brute-force protection
                self::log("login of the global account " . $creds["user"] . " failed with " . $scode .
                    ". check nextcloud_attachment_global_user and nextcloud_attachment_global_password");
                $result = ['status' => $this->user_login_allowed() ? 'login_required' : null];
                $_SESSION['plugins']['nextcloud_attachments']['login']['login_result'] = $result;
                return $result;
            }
            switch ($scode) {
                case 401:
                    //we can't use the password. an invalid app password can't be revoked anymore
                    $this->forget_app_password(false);
                    if ($allow_fallback && $source == "user" && $this->has_global_account()) {
                        //fall back to the global account
                        return $this->login_status(false);
                    }
                    $result = ['status' => $this->user_login_allowed() ? 'login_required' : null];
                    $_SESSION['plugins']['nextcloud_attachments']['login']['login_result'] = $result;
                    return $result;
                case 404:
                    $this->forget_app_password(true);
                    if ($allow_fallback && $source == "user" && $this->has_global_account()) {
                        //fall back to the global account
                        return $this->login_status(false);
                    }
                    //the username does not exist
                    $_SESSION['plugins']['nextcloud_attachments']['login']['login_result'] = ['status' => 'invalid_user'];
                    return ['status' => 'invalid_user'];
                case 200:
                case 207:
                    //we can log in
                    return ['status' => 'ok'];
                default:
                    //something weired happened
                    return ['status' => null, 'code' => $scode, 'message' => $res->getReasonPhrase()];
            }
        } catch (GuzzleException $e) {
            self::log_exception($this->rcmail->get_user_name() . " login check request failed", $e);
            return ['status' => null];
        }
    }

    /**
     * Action to log out and delete app password if possible
     * @return void
     */
    public function logout(): void
    {
        $this->forget_app_password(true);
        unset($_SESSION['plugins']['nextcloud_attachments']['login']);
        $this->rcmail->output->command('command', 'save');
    }

    /**
     * Hook to periodically check login result
     *
     */
    public function poll($param): void
    {
        //check if there is poll endpoint
        if (isset($_SESSION['plugins']['nextcloud_attachments']['login']['endpoint']) && isset($_SESSION['plugins']['nextcloud_attachments']['login']['token'])) {
            //poll it
            try {
                $res = $this->client->post($_SESSION['plugins']['nextcloud_attachments']['login']['endpoint'] . "?token=" . $_SESSION['plugins']['nextcloud_attachments']['login']['token']);

                //user finished login
                if ($res->getStatusCode() == 200) {
                    $body = $res->getBody()->getContents();
                    $data = json_decode($body, true);
                    if (isset($data['appPassword']) && isset($data['loginName'])) {
                        //save app password to user preferences
                        $this->store_app_password($data['loginName'], $data['appPassword']);
                        unset($_SESSION['plugins']['nextcloud_attachments']['login']);
                        if ($param["task"] == "settings") {
                            $this->rcmail->output->command('command', 'save');
                        }
                        $this->rcmail->output->command('plugin.nextcloud_login_result', ['status' => "ok"]);
                    }
                } else if ($res->getStatusCode() != 404) { //login timed out
                    unset($_SESSION['plugins']['nextcloud_attachments']['login']);
                }
            } catch (GuzzleException $e) {
                self::log_exception("poll failed", $e);
            }
        }
    }

    /**
     * Whether users may connect their own Nextcloud account with the login flow
     */
    private function user_login_allowed(): bool
    {
        return (bool)$this->rcmail->config->get(__("allow_user_login"), true);
    }

    /**
     * Whether the user connected their own Nextcloud account (and may use it)
     */
    private function has_app_password(): bool
    {
        if (!$this->user_login_allowed()) {
            return false;
        }
        $prefs = $this->rcmail->user->get_prefs()["nextcloud_login"] ?? null;
        return !empty($prefs["loginName"]) && !empty($prefs["appPassword"]);
    }

    /**
     * Whether a shared Nextcloud account for all users is configured
     */
    private function has_global_account(): bool
    {
        return !empty($this->rcmail->config->get(__("global_user")))
            && !empty($this->rcmail->config->get(__("global_password")));
    }

    /**
     * Which login is used for Nextcloud
     *
     * @return string|null "user" (own account from the login flow), "global" (shared account),
     *                     "mail" (Roundcube login) or null if there is no login worth trying
     */
    private function credential_source(): ?string
    {
        if ($this->has_app_password()) {
            return "user";
        }
        if ($this->has_global_account()) {
            return "global";
        }
        if ($this->rcmail->config->get(__("dont_try_mail_password"), false)) {
            return null;
        }
        return "mail";
    }

    /**
     * Credentials to use for Nextcloud.
     * app password from the login flow if present, the global account if configured,
     * the Roundcube login otherwise.
     *
     */
    private function get_credentials(): array
    {
        if ($this->has_app_password()) {
            $prefs = $this->rcmail->user->get_prefs();

            // migrate to encrypted passwords
            if (empty($prefs["nextcloud_login"]["encrypted"])) {
                if ($prefs["nextcloud_login"]["appPassword"] = $this->rcmail->encrypt($prefs["nextcloud_login"]["appPassword"])){
                    $prefs["nextcloud_login"]["encrypted"] = true;
                    $this->rcmail->user->save_prefs($prefs);
                } else {
                    $prefs = $this->rcmail->user->get_prefs(); //error: discard changes
                }
            }

            $nc_prefs = $prefs["nextcloud_login"];

            $password = empty($nc_prefs["encrypted"]) ? $nc_prefs["appPassword"] : $this->rcmail->decrypt($nc_prefs["appPassword"]);
            return [
                "user" => $nc_prefs["loginName"],
                "password" => (string)$password,
            ];
        }

        if ($this->has_global_account()) {
            return [
                "user" => (string)$this->rcmail->config->get(__("global_user")),
                "password" => (string)$this->rcmail->config->get(__("global_password")),
            ];
        }

        $username = $this->resolve_username($this->rcmail->get_user_name());
        return ["user" => $username, "password" => (string)$this->rcmail->get_user_password()];
    }

    private function store_app_password(string $login_name, string $app_password): void
    {
        $encrypted = $this->rcmail->encrypt($app_password);

        $prefs = $this->rcmail->user->get_prefs();
        $prefs["nextcloud_login"] = [
            "loginName" => $login_name,
            "appPassword" => $encrypted === false ? $app_password : $encrypted,
            "encrypted" => $encrypted !== false,
        ];
        $this->rcmail->user->save_prefs($prefs);
    }

    /**
     * Remove the stored app password, and revoke it on the server if requested
     */
    private function forget_app_password(bool $revoke): void
    {
        if (!$this->has_app_password()) {
            return;
        }

        if ($revoke) {
            $creds = $this->get_credentials();
            try {
                $this->client->delete($this->rcmail->config->get(__("server")) . "/ocs/v2.php/core/apppassword", [
                    'headers' => ['OCS-APIRequest' => 'true'],
                    'auth' => [$creds["user"], $creds["password"]]
                ]);
            } catch (GuzzleException $e) {
                self::log_exception($creds["user"] . " app password revocation failed", $e);
            }
        }

        $prefs = $this->rcmail->user->get_prefs();
        // must be null, unset keys are merged back by save_prefs
        $prefs["nextcloud_login"] = null;
        $this->rcmail->user->save_prefs($prefs);
    }
}