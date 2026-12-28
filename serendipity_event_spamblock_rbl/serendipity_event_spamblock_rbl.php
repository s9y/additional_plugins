<?php # 

if (IN_serendipity !== true) {
    die ("Don't hack!");
}


@serendipity_plugin_api::load_language(dirname(__FILE__));

class serendipity_event_spamblock_rbl extends serendipity_event
{
    var $filter_defaults;

    function introspect(&$propbag)
    {
        global $serendipity;

        $this->title = PLUGIN_EVENT_SPAMBLOCK_RBL_TITLE;

        $propbag->add('name',          PLUGIN_EVENT_SPAMBLOCK_RBL_TITLE);
        $propbag->add('description',   PLUGIN_EVENT_SPAMBLOCK_RBL_DESC);
        $propbag->add('stackable',     false);
        $propbag->add('author',        'Sebastian Nohn');
        $propbag->add('requirements',  array(
            'serendipity' => '1.2',
            'php'         => '4.1.0'
        ));
        $propbag->add('version',       '1.7');
        $propbag->add('event_hooks',    array(
            'frontend_saveComment' => true
        ));
        $propbag->add('configuration', array(
            'rbllist',
            'vpndetection',
            'vpndetection_key',
            'httpBL_key'));
        $propbag->add('groups', array('ANTISPAM'));

        $propbag->add('legal',    array(
            'services' => array(
                'httpbl.org' => array(
                    'url'  => '#',
                    'desc' => 'Checks submitted comment URLs through the HTTPBL'
                ),
                'vpndetection.io' => array(
                    'url'  => 'https://vpndetection.io/privacy',
                    'desc' => 'If enabled, receives the IP of a commenter to check whether it belongs to a VPN or Tor'
                ),
            ),
            'frontend' => array(
                'Comment URLs are checked by the HTTPBL, entered URLs and the visitors IP are passed through that service',
                'If the VPNDetection check is enabled, the IP of a commenter is sent to vpndetection.io to check whether it belongs to a VPN or Tor.',
            ),
            'backend' => array(
            ),
            'cookies' => array(
            ),
            'stores_user_input'     => false,
            'stores_ip'             => false,
            'uses_ip'               => true,
            'transmits_user_input'  => true
        ));

    }

    function introspect_config_item($name, &$propbag)
    {
        global $serendipity;

        switch($name) {

            case 'rbllist':
                $propbag->add('type', 'string');
                $propbag->add('name', PLUGIN_EVENT_SPAMBLOCK_RBLLIST);
                $propbag->add('description', PLUGIN_EVENT_SPAMBLOCK_RBLLIST_DESC);
                // old - as not good for comment spam (indigoxela)
                $propbag->add('default', 'blog.bl.zonecheck.org,sbl-xbl.spamhaus.org');
                break;
            case 'vpndetection':
                $propbag->add('type', 'radio');
                $propbag->add('name', PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION);
                $propbag->add('description', PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION_DESC);
                $propbag->add('default', 'none');
                $propbag->add('radio', array(
                    'value' => array('moderate', 'reject', 'none'),
                    'desc'  => array(PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION_MODERATE, PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION_REJECT, NONE)
                ));
                $propbag->add('radio_per_row', '1');
                break;
            case 'vpndetection_key':
                $propbag->add('type', 'string');
                $propbag->add('name', PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION_KEY);
                $propbag->add('description', PLUGIN_EVENT_SPAMBLOCK_VPNDETECTION_KEY_DESC);
                $propbag->add('default', '');
                break;
            case 'httpBL_key':
                $propbag->add('type', 'string');
                $propbag->add('name', PLUGIN_EVENT_SPAMBLOCK_HONEYPOT_KEY);
                $propbag->add('description', PLUGIN_EVENT_SPAMBLOCK_HONEYPOT_KEY_DESC);
                $propbag->add('default', '');
                break;
            default:
                return false;
        }

        return true;
    }

    function generate_content(&$title) {
        $title = $this->title;
    }

    /**
     * Asks VPNDetection whether an IP belongs to a VPN or Tor. When the lookup fails or the answer
     * doesn't say, this is false, so that an outage never holds back a comment.
     */
    function is_vpn_or_tor($ip) {
        // Private and reserved IPs are not sent anywhere
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }

        require_once S9Y_PEAR_PATH . 'HTTP/Request2.php';
        if (function_exists('serendipity_request_start')) serendipity_request_start();

        $answer = null;
        try {
            $req = new HTTP_Request2('https://api.vpndetection.io/' . rawurlencode($ip), HTTP_Request2::METHOD_GET, array('timeout' => 5));
            $key = trim((string)$this->get_config('vpndetection_key', ''));
            if ($key !== '') {
                $req->setHeader('X-Api-Key', $key);
            }
            $response = $req->send();
            if ($response->getStatus() == 200) {
                $answer = json_decode($response->getBody(), true);
            }
        } catch (HTTP_Request2_Exception $e) {
            $answer = null;
        }

        if (function_exists('serendipity_request_end')) serendipity_request_end();

        // Without a key, 'is_vpn' can be missing from the answer: that means unknown, not clean
        return is_array($answer)
            && ((isset($answer['is_vpn']) && $answer['is_vpn'] === true)
             || (isset($answer['is_tor']) && $answer['is_tor'] === true));
    }

    function event_hook($event, &$bag, &$eventData, $addData = null) {
        global $serendipity;

        $hooks = &$bag->get('event_hooks');

        if (isset($hooks[$event])) {

            switch($event) {
                case 'frontend_saveComment':
                    if (!is_array($eventData) || serendipity_db_bool($eventData['allow_comments'])) {

                        if (!isset($serendipity['csuccess'])) {
                            $serendipity['csuccess'] = 'true';
                        }

                        // Check for IP listed in RBL
                        $remoteIP = $_SERVER['REMOTE_ADDR'];

                        $rev = null;
                        if (filter_var($remoteIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                            $rev = implode('.', array_reverse(explode('.', $remoteIP)));
                        } elseif (filter_var($remoteIP, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                            $expanded = inet_ntop(inet_pton($remoteIP));
                            $rev = implode('.', array_reverse(str_split(str_replace(':', '', bin2hex(inet_pton($expanded))))));
                        }
                        
                        $listed = false;
                        if ($rev) {
                            $blacklists = explode(',', $this->get_config('rbllist', 'blog.bl.zonecheck.org,sbl-xbl.spamhaus.org'));
                            foreach ($blacklists as $bl) {
                                $check = "$rev.$bl";
                                if ($check != gethostbyname($check)) {
                                    $listed = true;
                                    break;
                                }
                            }
                        }

                        if ($listed) {
                            $eventData = array('allow_comments' => false);
                            $serendipity['messagestack']['comments'][] = PLUGIN_EVENT_SPAMBLOCK_ERROR_RBL . ' ('.$remoteIP.')';
                            return false;
                        }

                        // Check for IP used by a VPN or Tor. Trackbacks come from servers, so they are left out.
                        $vpn_action = $this->get_config('vpndetection', 'none');
                        if (($vpn_action == 'moderate' || $vpn_action == 'reject')
                            && $addData['type'] == 'NORMAL'
                            && !serendipity_userLoggedIn()
                            && $this->is_vpn_or_tor($remoteIP)) {
                            if ($vpn_action == 'reject') {
                                $eventData = array('allow_comments' => false);
                                $serendipity['messagestack']['comments'][] = PLUGIN_EVENT_SPAMBLOCK_ERROR_VPNDETECTION . ' ('.$remoteIP.')';
                                return false;
                            }
                            $eventData['moderate_comments'] = true;
                            $serendipity['csuccess']        = 'moderate';
                            $serendipity['moderate_reason'] = PLUGIN_EVENT_SPAMBLOCK_REASON_VPNDETECTION;
                        }

                        // Check for IP listed in http:BL
                        require_once ('httpbl.php');
                        $honeypot_apikey = $this->get_config('httpBL_key');

                        if (!empty($honeypot_apikey) ) {

                            $h=new http_bl($honeypot_apikey);

                            // known spammer
// DEBUG                    $remoteIP = '206.51.226.106';
                            // A quick tip for testing: change $remoteIP = '$_SERVER['REMOTE_ADDR']; on line 89 to e.g.
                            // $remoteIP = '109.200.6.202'; // Comments should get rejected as this ip is on both blacklists right now.
                            $r=$h->query($remoteIP);

                            if ($r==2) {
                                $eventData = array('allow_comments' => false);
                                $reason = PLUGIN_EVENT_SPAMBLOCK_REASON_HONEYPOT . $h->type_txt .' ['.$h->type_num .'] with a score of '. $h->score . ', last seen since '. $h->days . ' days';
                                $serendipity['messagestack']['comments'][] = $reason;
                            }
                            return false;
                        }
                    }
                    return true;
                    break;

                default:
                    return false;
                    break;
            }
        } else {
            return false;
        }
    }

}

/* vim: set sts=4 ts=4 expandtab : */
?>
