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

use html;
use html_checkbox;
use html_inputfield;
use html_select;
use IntlDateFormatter;

trait Preferences {
    /**
     * Hook to add info to compose preferences
     * @param $param array preferences list
     * @return array preferences list
     */
    public function add_preferences(array $param): array
    {
        $prefs = $this->rcmail->user->get_prefs();

//        self::log($prefs);

        $server = $this->rcmail->config->get(__("server"));
        $blocks = $param["blocks"];

        $login_result = $this->login_status();

        $username = $this->get_credentials()["user"];

        $can_disconnect = $this->has_app_password();

        if ($param["current"] == "compose") {
            //get the attachment sub folder
            $folder = $this->get_folder();

            $date_format = datefmt_create(
                $this->rcmail->get_user_language(),
                IntlDateFormatter::FULL,
                IntlDateFormatter::FULL,
                null,
                IntlDateFormatter::GREGORIAN,
                "Y/LLLL"
            );

            $layout_select = new html_select(["id" => __("folder_layout"), "value" => $prefs[__("user_folder_layout")] ?? "default", "name" => "_".__("folder_layout")]);
            $pp_links = new html_checkbox(["id" => __("password_protected_links"), "value" => "1", "name" => "_".__("password_protected_links")]);
            $exp_links = new html_checkbox(["id" => __("expire_links"), "value" => "1", "name" => "_".__("expire_links")]);

            $server_format_tokens = explode(":", $this->rcmail->config->get(__("folder_layout"), "flat"));

//            self::log($server_format_tokens);

            $server_format = match ($server_format_tokens[0]) {
                "flat" => htmlentities($this->gettext("folder_layout_flat")),
                "date" => htmlentities($this->gettext("folder_layout_date")). " (/" . $folder . "/" . (
                    function ($fmt) use ($date_format) {
                        $date_format->setPattern($fmt ?? "Y/LLLL");
                        return $date_format->format(time());
                    }
                    )($server_format_tokens[1] ?? "Y/LLLL")."/...)",
                "hash" => htmlentities($this->gettext("folder_layout_hash")). " (/" . $folder . "/" .(
                    function ($method, $depth) {
                        $hash = hash($method, "");
                        $hash_bytes = str_split($hash, 2);
                        $hash_n_bytes = array_slice($hash_bytes, 0, $depth);
                        return implode("/", $hash_n_bytes) . substr($hash, 2 * $depth);
                    })($server_format_tokens[1] ?? "sha1", $server_format_tokens[2] ?? 2)."/...)"
            };

            $layout_select->add([
                htmlentities($this->gettext("server_default")).$server_format,
                htmlentities($this->gettext("folder_layout_flat"))
            ], ["default", "flat"]);

            $formats = ["Y", "Y/LLLL", "Y/LLLL/dd", "Y/LL", "Y/LL/dd", "Y/ww","Y/ww/EEEE","Y/ww/E"];

            foreach ($formats as $format) {
                $date_format->setPattern($format);
                $ex = $date_format->format(time());
                $layout_select->add(htmlentities($this->gettext("folder_layout_date_".$format))." (/".$folder."/".$ex."/...)", "date:".$format);
            }

            $layout_select->add([
                htmlentities($this->gettext("folder_layout_hash"))." (/".$folder."/ad/c8/...)",
                htmlentities($this->gettext("folder_layout_hash"))." (/".$folder."/ad/c8/3b/...)",
                htmlentities($this->gettext("folder_layout_hash"))." (/".$folder."/ad/c8/3b/19/...)",
                htmlentities($this->gettext("folder_layout_hash"))." (/".$folder."/ad/c8/3b/19/e7/...)",
            ], ["hash:sha1:2", "hash:sha1:3", "hash:sha1:4", "hash:sha1:5"]);

            $language_select = new html_select(["id" => __("attached_html_lang"), "value" => $prefs[__("user_attached_html_lang")] ?? "default", "name" => "_".__("attached_html_lang")]);

            $slc = $this->rcmail->config->get(__("attached_html_lang"));
            $lc = array_map(fn ($k) => strtolower($k), array_keys($this->rcmail->list_languages()));
            if ($slc && in_array(strtolower($slc), $lc)) {
                $l = array_filter($this->rcmail->list_languages(), fn ($k) => strtolower($k) == strtolower($slc), ARRAY_FILTER_USE_KEY);
                $slc = array_keys($l)[0];
            } elseif ($slc) {
                error_log("invalid language code ".$slc);
                $slc = null;
            }
            $server_language = match ($slc) {
                null => htmlentities($this->gettext("display_language")),
                default => htmlentities($this->rcmail->list_languages()[$slc])
            };
            $language_select->add([
                htmlentities($this->gettext("server_default")).$server_language,
                htmlentities($this->gettext("display_language")),
            ], ["default", "display"]);

            $ls = $this->rcmail->list_languages();
            asort($ls);
            $language_select->add(array_values($ls), array_keys($ls));

            /** @noinspection JSUnresolvedReference */
            $blocks["plugin.nextcloud_attachments"] = [
                "name" => htmlentities($this->gettext("cloud_attachments")),
                "options" => [
                    "server" => [
                        "title" => htmlentities($this->gettext("cloud_server")),
                        "content" => html::a(["href" => $server, "target" => "_blank"], html::quote(parse_url($server, PHP_URL_HOST)))
                    ],
                    "connection" => [
                        "title" => htmlentities($this->gettext("status")),
                        "content" => match (true) {
                            $login_result["status"] == "ok" && $this->credential_source() == "global" =>
                                htmlentities($this->gettext("shared_account")) . ($this->user_login_allowed() ? " (<a href=\"#\" onclick=\"window.rcmail.nextcloud_login_button_click_handler(null, null)\">" . htmlentities($this->gettext("connect_own_account")) . "</a>)" : ""),
                            $login_result["status"] == "ok" =>
                                htmlentities($this->gettext("connected_as")) . " " . html::quote($username) . ($can_disconnect ? " (<a href=\"#\" onclick=\"rcmail.http_post('plugin.nextcloud_disconnect')\">" . htmlentities($this->gettext($this->has_global_account() ? "disconnect_use_shared" : "disconnect")) . "</a>)" : ""),
                            default =>
                                htmlentities($this->gettext("not_connected")) . ($this->user_login_allowed() ? " (<a href=\"#\" onclick=\"window.rcmail.nextcloud_login_button_click_handler(null, null)\">" . htmlentities($this->gettext("connect")) . "</a>)" : "")
                        }
                    ],


                ]
            ];

            if (!$this->rcmail->config->get(__("folder_layout_locked"), true)) {
                $blocks["plugin.nextcloud_attachments"]["options"]["folder_layout"] = [
                    "title" => htmlentities($this->gettext("folder_layout")),
                    "content" => $layout_select->show([$prefs[__("user_folder_layout")] ?? "default"])
                ];
            }

            if (!$this->rcmail->config->get(__("password_protected_links_locked"), true)) {
                $def = $this->rcmail->config->get(__("password_protected_links"), false) ? "1" : "0";
                $blocks["plugin.nextcloud_attachments"]["options"]["password_protected_links"] = [
                    "title" => htmlentities($this->gettext("password_protected_links")),
                    "content" => $pp_links->show($prefs[__("user_password_protected_links")] ?? $def)
                ];
            }

            if (!$this->rcmail->config->get(__("expire_links_locked"), true)) {
                $def = $this->rcmail->config->get(__("expire_links"), false);
                $blocks["plugin.nextcloud_attachments"]["options"]["expire_links"] = [
                    "title" => htmlentities($this->gettext("expire_links")),
                    "content" => $exp_links->show($prefs[__("user_expire_links")] ?? ($def === false ? "0" : "1"))
                ];
                $blocks["plugin.nextcloud_attachments"]["options"]["expire_links_after"] = [
                    "title" => htmlentities($this->gettext("expire_links_after")),
                    "content" => (new html_inputfield([
                        "type" => "number",
                        "min" => "1",
                        "id" => __("expire_links_after"),
                        "name" => "_".__("expire_links_after"),
                        "value" => $prefs[__("user_expire_links_after")] ?? ($def !== false ? $def : 7)]))->show()
                ];
            }

            if(!$this->rcmail->config->get(__("attached_html_lang_locked"), false)) {
                $blocks["plugin.nextcloud_attachments"]["options"]["attached_html_lang"] = [
                    "title" => htmlentities($this->gettext("attached_html_lang")),
                    "content" => $language_select->show([$prefs[__("user_attached_html_lang")] ?? "default"])
                ];
                $blocks["plugin.nextcloud_attachments"]["options"]["attached_html_lang_explain"] = [
                    "title" => '',
                    "content" => html::span(["style" => "color: rgb(200,200,200)"],$this->gettext("attached_html_lang_explain"))
                ];
            }
        }

        return ["blocks" => $blocks];
    }

    private function save_preferences(array $param) : array
    {
        if ($param["section"] != "compose") {
            return $param;
        }

        $formats = ["default", "flat", "date:Y", "date:Y/LLLL", "date:Y/LLLL/dd", "date:Y/LL", "date:Y/LL/dd",
            "date:Y/ww","date:Y/ww/EEEE","date:Y/ww/E", "hash:sha1:2", "hash:sha1:3", "hash:sha1:4", "hash:sha1:5"];
        $folder_layout = $_POST["_".__("folder_layout")] ?? null;
        if (!$this->rcmail->config->get(__("folder_layout_locked"), true) &&
            in_array($folder_layout, $formats)) {
            $param["prefs"][__("user_folder_layout")] = $folder_layout;
        }

        $pass_prot = $_POST["_".__("password_protected_links")] ?? null;
        if (!$this->rcmail->config->get(__("password_protected_links_locked"), true)) {
            $param["prefs"][__("user_password_protected_links")] = $pass_prot == 1;
        }

        $expire_links = $_POST["_".__("expire_links")] ?? null;
        $expire_links_after = $_POST["_".__("expire_links_after")] ?? null;
        if (!$this->rcmail->config->get(__("expire_links_locked"), true)) {
            $param["prefs"][__("user_expire_links")] = ($expire_links == 1 && intval($expire_links_after) > 0);
            if (intval($expire_links_after) > 0) {
                $param["prefs"][__("user_expire_links_after")] = intval($expire_links_after);
            }
        }

        $attached_html_lang = $_POST["_".__("attached_html_lang")] ?? null;
        if (!$this->rcmail->config->get(__("attached_html_lang_locked"), false)) {
            $param["prefs"][__("user_attached_html_lang")] = $attached_html_lang;
        }

        return $param;
    }
}