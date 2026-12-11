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

use DateInterval;
use DateTime;
use Exception;
use GuzzleHttp\Exception\GuzzleException;
use html;
use IntlDateFormatter;
use rcmail_output_html;
use SimpleXMLElement;


require_once dirname(__FILE__) . "/../Modifiable_Mail_mime.php";

trait UploadFile {
    /**
     * Hook to upload file
     *
     * Return upload information
     *
     * @param $data array attachment info
     * @return array attachment info
     */
    public function upload(array $data): array
    {
        self::debug(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4));
        self::debug("upload", $data);

        if (@$_REQUEST['_target'] !== "cloud") {
            //file not marked to cloud. we won't touch it.
            return $data;
        }

        $prefs = $this->rcmail->user->get_prefs();

        // we are not logged in, there is no global account, and we know mail password won't work, so we are not trying anything
        if ($this->credential_source() === null) {
            return ["status" => false, "abort" => true];
        }

        //get app password and username or use rc ones
        ["user" => $username, "password" => $password] = $this->get_credentials();

        $server = $this->rcmail->config->get(__("server"));
        $checksum = $this->rcmail->config->get(__("checksum"), "sha256");

        //server not configured
        if (empty($server) || empty($username)) {
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'no_config']);
            return ["status" => false, "abort" => true];
        }

        //get the attachment sub folder
        $folder = $this->get_folder();

        //full link with urlencoded folder (space must be %20 and not +)
        $folder_uri = $this->dav_files_uri($username) . "/" . implode("/", array_map("rawurlencode", explode("/", $folder)));

        //check folder
        /** @noinspection PhpUnhandledExceptionInspection */
        try {
            $res = $this->client->request("PROPFIND", $folder_uri, ['auth' => [$username, $password]]);
        } catch (GuzzleException $e) {
            self::log_exception("PROPFIND failed", $e);
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'folder_error']);
            return ["status" => false, "abort" => true, "error" => $e->getMessage()];
        }

        if ($res->getStatusCode() == 404) { //folder does not exist
            //attempt to create the folder
            $levels = explode("/", $folder);
            if ($this->rcmail->config->get(__("sync_exclude_lst"), false)) {
                //excluding the top folder covers everything below it
                $this->update_exclude($username, $password, $this->dav_files_uri($username), $levels[0]);
            }

            //create every level of the path, parents may exist already
            for ($i = 1; $i <= count($levels); $i++) {
                $level_uri = $this->dav_files_uri($username) . "/" . implode("/", array_map("rawurlencode", array_slice($levels, 0, $i)));
                try {
                    $res = $this->client->request("MKCOL", $level_uri, ['auth' => [$username, $password]]);
                } catch (GuzzleException $e) {
                    self::log_exception("MKCOL failed", $e);
                    $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'folder_error']);
                    return ["status" => false, "abort" => true, "error" => $e->getMessage()];
                }

                // 405: exists already, e.g. a parent, or created by a concurrent upload of a shared account
                if ($res->getStatusCode() == 201 || $res->getStatusCode() == 405) {
                    continue;
                }

                //creation failed
                $body = $res->getBody()->getContents();
                try {
                    $xml = new SimpleXMLElement($body);
                } catch (Exception $e) {
                    self::log_exception("xml parsing failed", $e);
                    $xml = [];
                }

                $this->rcmail->output->command('plugin.nextcloud_upload_result', [
                    'status' => 'mkdir_error',
                    'code' => $res->getStatusCode(),
                    'message' => $res->getReasonPhrase(),
                    'result' => json_encode($xml)
                ]);

                self::log($username . " mkcol failed " . $res->getStatusCode() . PHP_EOL . $body);
                return ["status" => false, "abort" => true, "error" => $res->getReasonPhrase()];
            }
        } else if ($res->getStatusCode() >= 400) { //we can't access the folder
            self::log($username . " propfind failed " . $res->getStatusCode() . PHP_EOL . $res->getBody()->getContents());
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'folder_error']);
            return ["status" => false, "abort" => true, "error" => $res->getReasonPhrase()];
        }


        // resolve the folder layout
        $folder_suffix = $this->resolve_destination_folder($folder_uri, $data["path"], $username, $password);

        if ($folder_suffix === false) {
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'folder_error']);
            return ["status" => false, "abort" => true];
        }
        if ($folder_suffix) {
            $folder .= "/" . $folder_suffix;
            $folder_uri .= "/" . implode("/", array_map("rawurlencode", explode("/", $folder_suffix)));
        }

        //get unique filename
        $filename = $this->unique_filename($folder_uri, $data["name"], $username, $password);

        if ($filename === false) {
            self::log($username . " filename determination failed");
            //it was not possible to find name
            //too many files?
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'name_error']);
            return ["status" => false, "abort" => true];
        }


        $size = filesize($data["path"]);
        $chunksize = 5 * 1024 * 1024; // 5MB
        $resource = fopen($data["path"], 'r');

        if ($size === false || $resource === false) {
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'upload_error']);
            return ["status" => false, "abort" => true];
        }

        if ($size < $chunksize) {
            try {
                $res = $this->client->put($folder_uri . "/" . rawurlencode($filename), [
                    "auth" => [$username, $password],
                    "body" => $resource,
                    "headers" => [
                        "If-None-Match" => "*"
                    ]
                ]);
            } catch (GuzzleException $e) {
                self::log_exception("PUT failed", $e);
                $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'upload_error', 'message' => $e->getMessage()]);
                if (is_resource($resource)) fclose($resource); // Guzzle closes the stream it was given
                return ["status" => false, "abort" => true];
            }

            if ($res->getStatusCode() >= 400){
                $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'upload_error', 'message' => $res->getReasonPhrase()]);
                if (is_resource($resource)) fclose($resource); // Guzzle closes the stream it was given
                return ["status" => false, "abort" => true];
            }
        } else {
            try {
                $upload_id = bin2hex(random_bytes(16));
            } catch (Exception) {
                $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'system_error']);
                fclose($resource);
                return ["status" => false, "abort" => true];
            }

            while ($size / $chunksize > 10_000) {
                $chunksize += 5 * 1024 * 1024;
            }

            if ($chunksize > 5 * 1024 * 1024 * 1024) { // > 5GB
                $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'size_error']);
                fclose($resource);
                return ["status" => false, "abort" => true];
            }

            self::debug("preparing chunked upload ", $size, $upload_id);

            try {
                $res = $this->client->request("MKCOL", $this->dav_upload_uri($username, $upload_id), [
                    "auth" => [$username, $password],
                    "headers" => [
                        "Destination" => $folder_uri . "/" . rawurlencode($filename)
                    ]
                ]);
            } catch (GuzzleException $e) {
                self::log_exception("uploads MKCOL failed", $e);
                $this->upload_error($upload_id, "", $e->getMessage());
                fclose($resource);
                return ["status" => false, "abort" => true];
            }

            if ($res->getStatusCode() >= 400){
                $this->upload_error($upload_id, $res->getBody()->getContents(), $res->getReasonPhrase());
                fclose($resource);
                return ["status" => false, "abort" => true];
            }

            self::debug($res->getStatusCode(), $res->getReasonPhrase(), $res->getBody()->getContents());

            $ctr = 1;

            while (($body = fread($resource, $chunksize)) !== false && $body !== "") {
                try {
                    $res = $this->client->put($this->dav_upload_uri($username, $upload_id) . "/" . sprintf("%05d", $ctr), [
                        "body" => $body,
                        "headers" => [
                            "Destination" => $folder_uri . "/" . rawurlencode($filename),
                            "OC-Total-Length" => $size
                        ],
                        "auth" => [$username, $password]
                    ]);
                } catch (GuzzleException $e) {
                    self::log_exception("uploads PUT failed", $e);
                    $this->upload_error($upload_id, "", $e->getMessage());
                    fclose($resource);
                    return ["status" => false, "abort" => true];
                }

                self::debug("chunk " . sprintf("%05d", $ctr), $res->getStatusCode()." ".$res->getReasonPhrase());

                if ($res->getStatusCode() >= 400){
                    $this->upload_error($upload_id, $res->getBody()->getContents(), $res->getReasonPhrase());
                    fclose($resource);
                    return ["status" => false, "abort" => true, "error" => $res->getReasonPhrase()];
                }

                $ctr++;
            }

            try {
                $res = $this->client->request("MOVE", $this->dav_upload_uri($username, $upload_id) . "/.file", [
                    "auth" => [$username, $password],
                    "headers" => [
                        "Destination" => $folder_uri . "/" . rawurlencode($filename),
                        "Overwrite" => "F",
                        "OC-Total-Length" => $size
                    ]
                ]);
            } catch (GuzzleException $e) {
                self::log_exception("uploads MOVE failed", $e);
                $this->upload_error($upload_id, "", $e->getMessage());
                return ["status" => false, "abort" => true];
            }

            self::debug("upload result", $res->getStatusCode(), $res->getReasonPhrase());

            if ($res->getStatusCode() >= 400){
                $this->upload_error($upload_id, $res->getBody()->getContents(), $res->getReasonPhrase());
                return ["status" => false, "abort" => true, "error" => $res->getReasonPhrase()];
            }

        }

        // the single PUT hands the stream to Guzzle, which closes it
        if (is_resource($resource)) {
            fclose($resource);
        }


        //create share link
        $id = $this->rcmail->user->ID . rand();
        $mime_name = str_replace("/", "-", $data["mimetype"]);
        $mime_generic_name = str_replace("/", "-", explode("/", $data["mimetype"])[0]) . "-x-generic";

        $icon_path = $this->home . "/icons/Yaru-mimetypes/";
        $mime_icon = file_exists($icon_path . $mime_name . ".png") ?
            file_get_contents($icon_path . $mime_name . ".png") : (
            file_exists($icon_path . $mime_generic_name . ".png") ?
                file_get_contents($icon_path . $mime_generic_name . ".png") :
                file_get_contents($icon_path . "unknown.png"));


        $exp_links = $this->rcmail->config->get(__("expire_links"), false);
        $exp_links_lock = $this->rcmail->config->get(__("expire_links_locked"), false);
        // an unlocked user choice overrides the global default, also when it disables expiry
        if ($exp_links_lock || !isset($prefs[__("user_expire_links")])) {
            $expiry_days = $exp_links > 0 ? $exp_links : false;
        } else {
            $expiry_days = $prefs[__("user_expire_links")] ? ($prefs[__("user_expire_links_after")] ?? 7) : false;
        }

        $form_params = [];
        if ($expiry_days) {
            $expire_date = new DateTime();
            $interval = DateInterval::createFromDateString($expiry_days ." days");

            $expire_date->add($interval);

            $form_params["expireDate"] = $expire_date->format(DATE_ATOM);
        }

        $pass_links = $this->rcmail->config->get(__("password_protected_links"), false);
        $pass_links_lock = $this->rcmail->config->get(__("password_protected_links_locked"), false);
        $pass_length = $this->rcmail->config->get(__("password_length"), 12);
        // default without lookalikes: 0O Il
        $pass_alphabets = $this->rcmail->config->get(__("password_alphabets"), ["123456789", "ABCDEFGHJKLMNPQRSTUVWXYZ", "abcdefghijkmnopqrstuvwxyz"]);

        if ($pass_links_lock || !isset($prefs[__("user_password_protected_links")])) {
            $use_password = (bool)$pass_links;
        } else {
            $use_password = (bool)$prefs[__("user_password_protected_links")];
        }

        if ($use_password) {
            $min_pass = array_map(function ($alphabet) {
                /** @noinspection PhpUnhandledExceptionInspection */
                return substr($alphabet, random_int(0, strlen($alphabet) - 1), 1);
            }, $pass_alphabets);
            $miss_len = $pass_length - count($min_pass);
            if ($miss_len > 0) {
                $fill_pass = str_split($this->random_from_alphabet($miss_len, implode($pass_alphabets)));
            } else {
                self::log("WARNING: requested password len smaller then number of character set to chose from");
                $fill_pass = [];
            }

            $share_password = array_merge($min_pass, $fill_pass);
            if(version_compare(PHP_VERSION, "8.2", ">=")) {
                /** @noinspection PhpFullyQualifiedNameUsageInspection */
                $r = new \Random\Randomizer();
                $share_password = $r->shuffleArray($share_password);
            } else {
                shuffle($share_password);
            }

            $form_params["password"] = implode($share_password);
        }

        try {
//            self::log($form_params);
            $res = $this->client->post($server . "/ocs/v2.php/apps/files_sharing/api/v1/shares", [
                "headers" => [
                    "OCS-APIRequest" => "true"
                ],
                "form_params" => [
                    "path" => $folder . "/" . $filename,
                    "shareType" => 3,
                    "publicUpload" => "false",
                    ...$form_params
                ],
                'auth' => [$username, $password]
            ]);

            $body = $res->getBody()->getContents();
//            self::log($form_params);
            if ($res->getStatusCode() == 200) { //upload successful
                $ocs = new SimpleXMLElement($body);
                //inform client for insert to body
                $this->rcmail->output->command("plugin.nextcloud_upload_result", [
                    'status' => 'ok',
                    'result' => [
                        'url' => (string)$ocs->data->url,
                        'file' => [
                            'name' => $data["name"],
                            'size' => filesize($data["path"]),
                            'mimetype' => $data["mimetype"],
                            'mimeicon' => base64_encode($mime_icon),
                            'id' => $id,
                            'group' => $data["group"],
                            ...$form_params
                        ]
                    ]
                ]);
                $url = (string)$ocs->data->url;
            } else { //link creation failed. Permission issue?
                $body = $res->getBody()->getContents();
                try {
                    $xml = new SimpleXMLElement($body);
                } catch (Exception $e) {
                    self::log($body);
                    self::log_exception($username . " xml parse failed", $e);
                    $xml = [];
                }
                $this->rcmail->output->command('plugin.nextcloud_upload_result', [
                    'status' => 'link_error',
                    'code' => $res->getStatusCode(),
                    'message' => $res->getReasonPhrase(),
                    'result' => json_encode($xml)
                ]);
                return ["status" => false, "abort" => true, "error" => $res->getReasonPhrase()];
            }
        } catch (GuzzleException $e) {
            self::log_exception($username . " share file failed", $e);
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'link_error']);
            return ["status" => false, "abort" => true];
        } catch (Exception $e) {
            self::log_exception($username . " xml parse failed", $e);
            $this->rcmail->output->command('plugin.nextcloud_upload_result', ['status' => 'link_error']);
            return ["status" => false, "abort" => true];
        }

//        $this->rcmail->get_address_book()
        $tmpl = file_get_contents($this->home . "/templates/attachment.html");
        // TODO this has to be message dependent not user dependent
        /** @noinspection PhpUnusedLocalVariableInspection */
        $dlang = $this->rcmail->user->language;

        if ($this->rcmail->config->get(__("attached_html_lang_locked"), false)) {
            $dlang = match ($this->rcmail->config->get(__("attached_html_lang"))) {
                null, "display" => $this->rcmail->user->language,
                default => $this->rcmail->config->get(__("attached_html_lang"))
            };
        } else {
            $dlang_user = $prefs[__("user_attached_html_lang")] ?? null;
            $dlang = match ($dlang_user) {
                null, "default" => $this->rcmail->config->get(__("attached_html_lang"), $this->rcmail->user->language),
                "display" => $this->rcmail->user->language,
                default => $dlang_user
            };
        }

        // Save the current Session language and load the new language as a whole
        $current_language = $_SESSION['language'];
        $this->rcmail->load_language($dlang);
        // these need to be added back
        $this->add_texts("l10n/");

        // We are in JSON output mode here to we need to craft an HTML environment
        $html = new rcmail_output_html("mail", false);

        // Object handlers for templated labels
        $html->add_handler("plugin.nextcloud_attachments.attachment_preamble", function (/* @noinspection PhpUnusedParameterInspection */$ignore) use ($data) {
            return html::tag("p", null,
                $this->gettext(["name" => "file_is_filelink_download_below", "vars" => ["filename" => html::quote($data["name"])]]));
        });

        $html->add_handler("plugin.nextcloud_attachments.attachment_disclaimer", function(/* @noinspection PhpUnusedParameterInspection */$ignore) use ($server) {
            return html::tag("p", null,
                $this->gettext(["name" => "attachment_disclaimer", "vars" => ["serverurl" => html::quote($server)]]));
        });

        $html->add_handler("plugin.nextcloud_attachments.copyright", function(/* @noinspection PhpUnusedParameterInspection */$ignore) use ($server) {
            return html::tag("p", null,
                $this->gettext(["name" => "copyright", "vars" => [
                    "repolocation" => html::tag("a", [
                        "href" => "https://github.com/bennet0496/nextcloud_attachments",
                        "style" => "color: rgb(200,200,200);"],
                        "nextcloud_attachments"),
                    "author" => html::tag("a", [
                        "href" => "https://github.com/bennet0496",
                        "style" => "color: rgb(200,200,200);"],
                        "Bennet B.")]])).
                html::tag("p", ["style" => "margin-top: -16px"], $this->gettext("icons").
                    ': <a style="color: rgb(200,200,200);" href="https://github.com/ubuntu/yaru">Ubuntu Yaru</a> (CC BY-SA 4.0), '.
                     '<a style="color: rgb(200,200,200);" href="https://developers.google.com/fonts/docs/material_icons">'.
                    'Material Icons</a> (Apache License 2.0).');
        });

        $fs = filesize($data["path"]);
        $u = ["", "k", "M", "G", "T"];
        for ($i = 0; $fs > 800.0 && $i <= count($u); $i++) {
            $fs /= 1024;
        }

        // template environment variables for "simple" replacement
        $html->set_env("FILENAME", $data["name"]);
        $html->set_env("FILEURL", $url);
        $html->set_env("SERVERURL", $server);
        $html->set_env("FILESIZE", round($fs, 1) . " " . $u[$i] . "B");
        $html->set_env("ICONBLOB", base64_encode($mime_icon));
        $html->set_env("CHECKSUM", strtoupper($checksum) . " " . hash_file($checksum, $data["path"]));
        $html->set_env("PASSWORD", @$form_params["password"]);

        // another hacky object handler
        $html->add_handler("plugin.nextcloud_attachments.valid_until", function(/* @noinspection PhpUnusedParameterInspection */$ignore) use (&$form_params, &$expire_date, $dlang) {
            if (isset($form_params["expireDate"]) && isset($expire_date)){
                $fmt = new IntlDateFormatter($dlang, IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE);
                $fmt->format($expire_date);
                return $this->gettext(["name" => "valid_until_expires", "vars" => [
                    "validuntil" => $fmt->format($expire_date) ]]);
            } else {
                return $this->gettext("deletion");
            }
        });

        $html->set_env("REPOLOCATION", "<a style='color: rgb(200,200,200);' href='https://github.com/bennet0496/nextcloud_attachments'>nextcloud_attachments</a>");
        $html->set_env("AUTHOR", "<a style='color: rgb(200,200,200);' href='https://github.com/bennet0496'>Bennet B.</a>");

        // parse the template
        $tmpl = $html->just_parse($tmpl);

        // Restore original language, so UI lang doesn't change. Which it shouldn't?
        $this->rcmail->load_language($current_language);
        $this->add_texts("l10n/");


        // Minimize HTML
        // https://stackoverflow.com/a/6225706
        $search = array(
            '/>[^\S ]+/',     // strip whitespaces after tags, except space
            '/[^\S ]+</',     // strip whitespaces before tags, except space
            '/(\s)+/',         // shorten multiple whitespace sequences
            '/<!--(.|\s)*?-->/' // Remove HTML comments
        );

        $replace = array(
            '>',
            '<',
            '\\1',
            ''
        );

        $tmpl = preg_replace($search, $replace, $tmpl);

        unlink($data["path"]);

        // use common temp dir for file uploads
        $tmpfname = \rcube_utils::temp_filename('cattmnt');

        file_put_contents($tmpfname, $tmpl);

        $_SESSION['plugins']['nextcloud_attachments']['files'][$data["group"]][$id] = $tmpfname;

        self::debug('generated attach template for ' . $data["name"] . ' (' . strlen($tmpl) . ' bytes)');

        //return a html page as attachment that provides the download link
        return [
            "id" => $id,
            "group" => $data["group"],
            "status" => true,
            "name" => $data["name"] . ".html", //append html suffix
            "mimetype" => "text/html",
            "data" => $tmpl, //just return the few KB text, we deleted the file
            "path" => $tmpfname, //"cloud:".$folder . "/" . $filename,
            "size" => strlen($tmpl),
            "target" => "cloud", //cloud attachment meta data
            "uri" => $url . "/download",
            "remote_path" => $folder . "/" . $filename,
            "remote_user" => $username, //account the file was uploaded with
            "break" => true //no other plugin should process this attachment future
        ];
    }

    private function upload_error(string $upload_id, string $res_body, string $reason): void
    {
        ["user" => $username, "password" => $password] = $this->get_credentials();

        try {
            $xml = new SimpleXMLElement($res_body);
        } catch (Exception $e) {
            self::debug($res_body);
            self::log_exception($username . " xml parsing failed", $e);
            $xml = [];
        }

        $this->rcmail->output->command('plugin.nextcloud_upload_result', [
            'status' => 'upload_error', 'message' => $reason, 'result' => json_encode($xml)]);

        try {
            $this->client->delete($this->dav_upload_uri($username, $upload_id), ["auth" => [$username, $password]]);
        } catch (GuzzleException) {
            // #WeTried :(
        }
    }

    /**
     * Folder to upload to, relative to the Nextcloud account's root
     *
     * @return string folder path, levels separated by "/"
     */
    protected function get_folder(): string
    {
        $folder = $this->localized_folder($this->rcmail->config->get(__("folder"), "Mail Attachments"));

        if ($this->credential_source() == "global") {
            //everybody shares the account, so give every user a sub-folder
            $global_folder = $this->rcmail->config->get(__("global_folder"));
            $folder = empty($global_folder) ? $folder . "/%e" : $this->localized_folder($global_folder);
        }

        $folder = $this->resolve_folder_path($folder);

        //never upload to the root folder
        return $folder === "" ? "Mail Attachments" : $folder;
    }

    /**
     * Pick the folder name for the user's locale from a locale-keyed array
     *
     * @param string|array $folder folder name, or ["en_US" => "Mail Attachments", "de_DE" => "E-Mail Anhänge", ...]
     * @return string folder name
     */
    private function localized_folder(string|array $folder): string
    {
        if (is_array($folder)) {
            $keys = array_map(fn ($k) => strtolower($k), array_keys($folder));
            if (in_array(strtolower($this->rcmail->get_user_language()), $keys)) {
                $folder = array_first(array_filter($folder,
                    fn ($k) => strtolower($this->rcmail->get_user_language()) == strtolower($k), ARRAY_FILTER_USE_KEY));
            } else if (in_array("en_us", $keys)) {
                $folder = array_first(array_filter($folder,
                    fn ($k) => "en_us" == strtolower($k), ARRAY_FILTER_USE_KEY));
            } else {
                $folder = array_first($folder);
            }
        }
        return (string)$folder;
    }

    public function draft_restore($param) {
        self::debug("draft_restore", $param);

        if (!array_key_exists('param', $param) || empty($param['param']['draft_uid']) || empty($param['param']['mbox']))
            return $param;

        $attachments = [];
        /**
         * @var \rcube_message_header $msg
         */
        $msg = $this->rcmail->storage->get_message($param['param']['draft_uid'], $param['param']['mbox']);
//        self::debug($msg);

        if (empty($msg) || empty($msg->structure) || empty($msg->structure->parts)) {
            return $param;
        }

        foreach ($msg->structure->parts as /** @var \rcube_message_part $part */ $part) {
            $raw_headers = $this->rcmail->storage->get_raw_headers($msg->uid, $part->mime_id);
            if ((array_key_exists("x-mozilla-cloud-part",$part->headers) && str_starts_with($part->headers['x-mozilla-cloud-part'], "cloudFile")) ||
                ($part->mimetype == 'text/html' && str_contains($raw_headers,'X-Mozilla-Cloud-Part: cloudFile'))) {
                self::debug($part);
                $tmpfname = \rcube_utils::temp_filename('cattmnt');

                $body = $this->rcmail->storage->get_body($msg->uid, $part->mime_id);
                file_put_contents($tmpfname, $body);

                if (array_key_exists('x-mozilla-cloud-part', $part->headers)) {
                    $uri = str_replace("cloudFile; url=", "", $part->headers['x-mozilla-cloud-part']);
                } else {
                    preg_match("/X-Mozilla-Cloud-Part: cloudFile; url=(.*?)\r?\n/", $raw_headers, $matches);
                    self::debug($matches);
                    $uri = $matches[1] ?? null;
                }

                $attachments[] = [
                    "status" => true,
                    "name" => $part->filename,
                    "mimetype" => "text/html",
                    "path" => $tmpfname,
                    "size" => strlen($body),
                    "target" => "cloud", //cloud attachment meta data
                    "uri" => $uri,
                    "break" => true //no other plugin should process this attachment future
                ];
            }
        }

        return [...$param, "attachments" => $attachments];
    }

    public function save($param)
    {
        self::debug("attachment_save", $param);

        $param['id']     = $this->rcmail->user->ID . rand();
        $param['status'] = true;

        // Note the file for later cleanup
        $_SESSION['plugins']['nextcloud_attachments']['files'][$param['group']][$param['id']] = $param['path'];

        return $param;
    }
}
