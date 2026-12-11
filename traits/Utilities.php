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

use Exception;
use GuzzleHttp\Exception\GuzzleException;
use IntlDateFormatter;
use InvalidArgumentException;
use rcmail;

function __(string $val): string
{
    return NC_ATTACH_PREFIX . "_" . $val;
}

trait Utilities
{

    private static function log(...$lines): void
    {
        $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
        $bt0 = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[0];
        if ($bt["function"] == "debug" || $bt["function"] == "log_exception") {
            $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[2];
            $bt0 = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 3)[1];
        }
        $func = $bt["function"];
        $cls = $bt["class"];
        $fline = $bt0["line"];

        foreach ($lines as $line) {
            if (!is_string($line)) {
                $line = print_r($line, true);
            }
            $llines = explode(PHP_EOL, $line);
            rcmail::write_log(NC_ATTACH_LOG_FILE, "[" . NC_ATTACH_PREFIX . "] {" . $cls . "::" . $func . ":".$fline. "} " . $llines[0]);
            unset($llines[0]);
            if (count($llines) > 0) {
                foreach ($llines as $l) {
                    rcmail::write_log(NC_ATTACH_LOG_FILE, str_pad("...", strlen("[" . NC_ATTACH_PREFIX . "] "), " ", STR_PAD_BOTH) . "{" . $cls . "::" . $func . ":".$fline. "} " . $l);
                }
            }
        }
    }

    private static function log_exception(string $context, \Throwable $e): void
    {
        $line = $context . ": " . get_class($e) . ": " . $e->getMessage();
        if ($e instanceof \GuzzleHttp\Exception\RequestException) {
            $uri = $e->getRequest()->getUri()->withUserInfo("");
            $line .= " (" . $e->getRequest()->getMethod() . " " . $uri . ")";
        }
        self::log($line);
    }

    private static function debug(...$lines): void
    {
        if (rcmail::get_instance()->config->get('devel_mode', false) || rcmail::get_instance()->config->get(__('debug'), false)){
            self::log(...$lines);
        }
    }

    private function dav_files_uri(string $user): string
    {
        return $this->rcmail->config->get(__("server")) . "/remote.php/dav/files/" . rawurlencode($user);
    }

    private function dav_upload_uri(string $user, string $upload_id): string
    {
        return $this->rcmail->config->get(__("server")) . "/remote.php/dav/uploads/" . rawurlencode($user). "/". $upload_id;
    }

    /**
     * Detect whether the user should be allowed to interact with the plugin
     *
     * @return bool true if use is excluded
     */
    private function is_disabled(): bool
    {
        if(!isset($_SESSION['plugins']['nextcloud_attachments']['disabled'])) {
            // address book lookup cache
            $_SESSION['plugins']['nextcloud_attachments']['disabled'] = $this->check_disabled();
        }

        return $_SESSION['plugins']['nextcloud_attachments']['disabled'];
    }

    private function check_disabled(): bool
    {
        $ex = $this->rcmail->config->get(__("exclude_users"), []);
        $exg = $this->rcmail->config->get(__("exclude_users_in_addr_books"), []);
        $exa = $this->rcmail->config->get(__("exclude_users_with_addr_book_value"), []);
        $exag = $this->rcmail->config->get(__("exclude_users_in_addr_book_group"), []);

        // exclude directly deny listed users
        if (is_array($ex) && (in_array($this->rcmail->get_user_name(), $ex) || in_array($this->resolve_username(), $ex) || in_array($this->rcmail->get_user_email(), $ex))) {
            self::log("access for " . $this->resolve_username() . " disabled via direct deny list");
            return true;
        }

        // exclude directly deny listed address books
        if (is_array($exg) && count($exg) > 0) {
            foreach ($exg as $book_id) {
                $abook = $this->rcmail->get_address_book($book_id);
                if ($abook && ($entries = $this->search_self($abook)) && $entries->count > 0) {
                    self::log("access for " . $this->resolve_username() .
                        " disabled in " . $abook->get_name() . " because they exist in there");
                    return true;
                }
            }
        }

        // exclude users with a certain attribute in an address book
        if (is_array($exa) && count($exa) > 0) {
            // value not properly formatted
            if (!is_array($exa[0])) {
                $exa = [$exa];
            }
            foreach ($exa as $val) {
                if (count($val) == 3) {
                    $book = $this->rcmail->get_address_book($val[0]);
                    $attr = $val[1];
                    $match = $val[2];

                    if (!$book) {
                        self::log("address book " . $val[0] . " not found");
                        continue;
                    }

                    $entries = $this->search_self($book);
                    if ($entries) {
                        while ($e = $entries->iterate()) {
                            if (array_key_exists($attr, $e) && ($e[$attr] == $match ||
                                    (is_array($e[$attr]) && in_array($match, $e[$attr])))) {
                                self::log("access for " . $this->resolve_username() .
                                    " disabled in " . $book->get_name() . " because of " . $attr . "=" . $match);
                                return true;
                            }
                        }
                    }
                }
            }
        }

        // exclude users in groups
        if (is_array($exag) && count($exag) > 0) {
            if (!is_array($exag[0])) {
                $exag = [$exag];
            }
            foreach ($exag as $val) {
                if (count($val) == 2) {
                    $book = $this->rcmail->get_address_book($val[0]);
                    $group = $val[1];

                    if (!$book) {
                        self::log("address book " . $val[0] . " not found");
                        continue;
                    }

                    $groups = $book->get_record_groups(base64_encode($this->resolve_username()));

                    if (is_array($groups) && in_array($group, $groups)) {
                        self::log("access for " . $this->resolve_username() .
                            " disabled in " . $book->get_name() . " because of group membership " . $group);
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Search the current user in an address book
     */
    private function search_self(\rcube_addressbook $book): ?\rcube_result_set
    {
        $has_uid = array_key_exists("uid", $book->coltypes) || in_array("uid", $book->coltypes);
        if ($has_uid) {
            return $book->search(["email", "uid"], [$this->rcmail->get_user_email(), $this->resolve_username()]);
        }
        return $book->search("email", $this->rcmail->get_user_email());
    }

    /**
     * Helper to resolve Roundcube username (email) to Nextcloud username
     *
     * Returns resolved name.
     *
     * @param $user string The username
     * @return string
     */
    private function resolve_username(string $user = ""): string
    {
        $username_tmpl = $this->rcmail->config->get(__("username"));
        $values = $this->user_placeholders($user);

        return str_replace(array_keys($values), $values, $username_tmpl);
    }

    /**
     * Values of the user placeholders (%s, %i, %e, %l, %u, %d, %h)
     *
     * @param $user string verbatim Roundcube username, defaults to the current user
     * @return array placeholder => value
     */
    private function user_placeholders(string $user = ""): array
    {
        if (empty($user)) {
            // verbatim roundcube username
            $user = $this->rcmail->user->get_username();
        }

        $mail = $this->rcmail->user->get_username("mail");
        $mail_local = $this->rcmail->user->get_username("local");
        $mail_domain = $this->rcmail->user->get_username("domain");

        $imap_user = empty($_SESSION['username']) ? $mail_local : @$_SESSION['username'];

        return [
            "%s" => (string)$user,
            "%i" => (string)$imap_user,
            "%e" => (string)$mail,
            "%l" => (string)$mail_local,
            "%u" => (string)$mail_local,
            "%d" => (string)$mail_domain,
            "%h" => (string)($_SESSION['storage_host'] ?? ""),
        ];
    }

    /**
     * Replace user placeholders in a folder path and clean it up
     *
     * Placeholder values can't add folder levels or climb up ("/", "\" become "_"),
     * empty, "." and ".." levels are dropped.
     *
     * @param $path string folder path, levels separated by "/"
     * @return string cleaned folder path, may be empty
     */
    private function resolve_folder_path(string $path): string
    {
        $values = array_map(fn($v) => str_replace(["/", "\\"], "_", $v), $this->user_placeholders());
        $path = str_replace(array_keys($values), $values, $path);

        $levels = array_filter(array_map("trim", explode("/", $path)),
            fn($level) => $level !== "" && $level !== "." && $level !== "..");

        return implode("/", $levels);
    }

    /**
     * Helper to find unique filename in upload folder.
     *
     * Returns filename or false if resolution failed.
     * Resolution fails after >100 iterations or on server error
     *
     * @param $folder_uri string base uri
     * @param $filename string start filename
     * @param $username string login
     * @param $password string login
     * @return bool|string unique filename or false on error
     * @noinspection PhpUnusedPrivateMethodInspection
     */
    private function unique_filename(string $folder_uri, string $filename, string $username, string $password): bool|string
    {
        $fn = $filename;
        $i = 0;

        try {
            //iterate the folder until the filename is unique.
            while (($code = $this->client->request("PROPFIND", $folder_uri . "/" . rawurlencode($fn),
                    ['auth' => [$username, $password]])->getStatusCode()) != 404) {
                $d = strrpos($filename, ".");
                if (!$d) {
                    // no extension (or dotfile), append the counter
                    $d = strlen($filename);
                }
                $fn = substr($filename, 0, $d) . " " . ++$i . substr($filename, $d);
                if ($i > 100 || $code >= 500) {
                    return false;
                }
            }
        } catch (GuzzleException $e) {
            self::log_exception($username . " file request failed", $e);
            return false;
        }

        return $fn;
    }

    /** @noinspection PhpUnusedPrivateMethodInspection */
    private function resolve_destination_folder(string $folder_uri, string $file_path, string $username, string $password) : string | false
    {
        $folder_layout_locked = $this->rcmail->config->get(__("folder_layout_locked"), true);

        if ($folder_layout_locked) {
            $folder_layout = $this->rcmail->config->get(__("folder_layout"), "flat");
        } else {
            $prefs = $this->rcmail->user->get_prefs();
            $user_folder_layout = @$prefs[__("user_folder_layout")];
            $folder_layout = match ($user_folder_layout) {
                "default", null => $this->rcmail->config->get(__("folder_layout"), "flat"),
                default => @$prefs[__("user_folder_layout")]
            };
        }

        if (str_starts_with($folder_layout, "hash")) {
            $tokens = explode(":", $folder_layout);
            $path_checksum = count($tokens) > 1 ? $tokens[1] : "sha1";
            $path_hash = strtolower(hash_file($path_checksum, $file_path));
            $hash_byte_len = strlen($path_hash) / 2;
            if ($hash_byte_len != floor($hash_byte_len)) {
                return false;
            }
            $depth = min(count($tokens) > 2 ? $tokens[2] : 2, $hash_byte_len);
            $path_tokens = array_slice(str_split($path_hash, 2), 0, $depth);

            //drop to folder creation below
        } else if (str_starts_with($folder_layout, "date")) {
            $tokens = explode(":", $folder_layout);
            $date_format = datefmt_create(
                $this->rcmail->get_user_language(),
                IntlDateFormatter::FULL,
                IntlDateFormatter::FULL,
                null,
                IntlDateFormatter::GREGORIAN,
                $tokens[1] ?? "Y/LLLL"
            );

            $path = datefmt_format($date_format, time());
            $path_tokens = explode("/", trim($path, "/"));
            //drop to folder creation below
        } else {
            return "";
        }

        for($i=1; $i <= count($path_tokens); $i++) {
            $path = implode("/", array_map(function($t){return rawurlencode($t);}, array_slice($path_tokens,0, $i)));
            $path = str_ends_with($path, "/") ? $path : $path."/";

            try {
                $res = $this->client->request("PROPFIND", $folder_uri . "/" . $path, ['auth' => [$username, $password]]);
            } catch (GuzzleException $e) {
                self::log_exception("PROPFIND failed", $e);
                return false;
            }
            if ($res->getStatusCode() == 404) {
                try {
                    $mkdir_res = $this->client->request("MKCOL", $folder_uri . "/" . $path, ['auth' => [$username, $password]]);
                } catch (GuzzleException $e) {
                    self::log_exception("MKCOL failed", $e);
                    return false;
                }
                if ($mkdir_res->getStatusCode() >= 400) {
                    return false;
                }
            } elseif ($res->getStatusCode() >= 400) {
                return false;
            }
        }

        return implode("/", $path_tokens);
    }

    /**
     * @noinspection PhpUnusedPrivateMethodInspection
     */
    private function update_exclude(string $username, string $password, string $base_uri, string $folder): void
    {
        try{
            $res = $this->client->get( $base_uri. "/.sync-exclude.lst", ['auth' => [$username, $password]]);
            if ($res->getStatusCode() == 404) {
                $list = [$folder];
            } else if ($res->getStatusCode() == 200) {
                $list = explode(PHP_EOL, $res->getBody()->getContents());
                if (!preg_grep("/^" . preg_quote($folder, "/") . "\/?$/", $list)) {
                    $list[] = $folder;
                }
            } else {
                // don't overwrite a list we couldn't read
                self::log($username . " reading .sync-exclude.lst failed: " . $res->getStatusCode());
                return;
            }
            $this->client->put($base_uri. "/.sync-exclude.lst", ['auth' => [$username, $password], 'body' => implode(PHP_EOL, $list)]);
        } catch (GuzzleException $e) {
            self::log_exception("update exclude list failed", $e);
        }
    }

    /**
     * @throws Exception
     * @noinspection PhpUnusedPrivateMethodInspection
     */
    private function random_from_alphabet(int $len, string|array $alphabet): string {
        if ($len < 1) {
            throw new InvalidArgumentException("$len is less than or equal to 0");
        }
        if (is_string($alphabet)) {
            $alphabet = str_split($alphabet);
        }
        $result = "";
        for ($i = 0; $i < $len; $i++) {
            $result .= $alphabet[random_int(0, count($alphabet) - 1)];
        }
        return $result;
    }
}
