<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Authentication Plugin: Drupal Services Single Sign-on
 *
 * This module is based on work by Arsham Skrenes.
 * This module will look for a Drupal cookie that represents a valid,
 * authenticated session, and will use it to create an authenticated Moodle
 * session for the same user. The Drupal user will be synchronized with the
 * corresponding user in Moodle. If the user does not yet exist in Moodle, it
 * will be created.
 *
 * PHP version 5
 *
 * @package  auth_drupalservices
 * @author   Dave Cannon <dave@baljarra.com>
 * @license  http://www.gnu.org/copyleft/gpl.html GNU Public License
 * @link     https://github.com/cannod/moodle-drupalservices
 *
 * @copyright  2018 Carlos Escobedo <carlos@moodle.com>
 */

// Abusive PSR12 rule : adds useless spaces in string concatenation.
// phpcs:disable PSR12.Operators.OperatorSpacing.NoSpaceBefore
// phpcs:disable PSR12.Operators.OperatorSpacing.NoSpaceAfter
// phpcs:disable moodle.Commenting.ValidTags.Invalid

// *****************************************************************************************
// defines an object for working with a remote API, not using Drupal API
/**
 * RemoteAPI class.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
 */
class RemoteAPI {

    /** @var mixed Drupalversion. */
    public $drupalversion;

    /** @var mixed Gateway. */
    public $gateway;

    /** @var mixed Host uri. */
    public $host_uri;

    /** @var mixed Endpoint uri. */
    public $endpoint_uri;

    /** @var array Status. */
    public $status;

    /** @var mixed Session. */
    public $session;    // The session name (obtained at login).

    public $sessid;     // The session id (obtained at login).

    protected $logoutToken;

    /** @var mixed CSRFToken. */
    protected $CSRFToken;

    /** @var array Curldefaults. */
    public $curldefaults = [
        CURLOPT_FAILONERROR => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => false,
    ];

    const RemoteAPI_status_unconnected = 0;
    const RemoteAPI_status_loggedin    = 1;

    // *****************************************************************************
    /**
     * Constructor.
     * @param mixed $hosturi
     * @param array $status
     * @param mixed $drupalsession
     * @param int $timeout
     */
    public function __construct($hosturi, $status = self::RemoteAPI_status_unconnected, $drupalsession = [], $timeout = 60 ) {

        $this->drupalversion = get_config('auth_drupalservices', 'drupalversion');
        $config = get_config('auth_drupalservices');

        $this->host_uri = $hosturi;
        if ($config) {
            $this->endpoint_uri = $hosturi.'/moodlesso';
        } else {
            $this->endpoint_uri = $hosturi;
        }

        $this->curldefaults[CURLOPT_TIMEOUT] = $timeout;
        $this->status  = $status;
        if (isset($drupalsession['session_name'])) {
            $this->session = $drupalsession['session_name'];
            $this->sessid = $drupalsession['session_id'];
        }
        $this->CSRFToken = '';
        $this->logoutToken = '';
    }

    // *****************************************************************************
    // after login, the string generated here needs to be included in any http headers,
    // under the key 'Cookie':
    /**
     * Getcookieheader.
     * @return mixed
     */
    private function getcookieheader() {
        return $this->session.'='.$this->sessid;
    }

    // *****************************************************************************
    // after login, the string generated here needs to be included in any http headers,
    // under the key 'X-CSRF-Token':
    /**
     * Getcsrftokenheader.
     * @return string
     */
    private function getcsrftokenheader() {
        return 'X-CSRF-Token: '.$this->CSRFToken;
    }

    /**
     * Getcsrftoken.
     * @return mixed
     */
    private function getcsrftoken() {

        if ($this->drupalversion < 8) {
            $url = $this->endpoint_uri.'/user/token';
            $response = $this->CurlHttpRequest('RemoteAPI->Token', $url, 'POST', "", true, true);
        } else {
            $url = $this->host_uri.'/session/token?_format=json';
            $response = $this->CurlHttpRequest('RemoteAPI->Token', $url, 'GET', "", true, true);
        }

        if (@$response->info['http_code'] <> 200) {
            if (function_exists('debug_trace')) {
                debug_trace(" Token query error : ".print_r($response, true), TRACE_ERRORS);
            }
            return false;
        }

        if ($this->drupalversion < 8) {
            return @$response->response->token;
        } else {
            return @$response->body;
        }
    }

    // *****************************************************************************
    // return the standard set of curl options for a POST
    /**
     * Getcurlpostoptions.
     * @param string $url
     * @param object $data
     * @param mixed $includeauthcookie
     * @param mixed $includecsrftoken
     * @return mixed
     */
    private function getcurlpostoptions($url, $data, $includeauthcookie = false, $includecsrftoken = false ) {
        $ret = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => ['Accept: */*'],
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_SSL_VERIFYPEER => false,
        ] + $this->curldefaults;

        if ($includeauthcookie) {
            $ret[CURLOPT_COOKIE] = $this->GetCookieHeader();
        }

        if ($includecsrftoken) {
            $ret[CURLOPT_HTTPHEADER][] = $this->GetCSRFTokenHeader();
        }

        return $ret;
    }

    // *****************************************************************************
    // return the standard set of curl options for a GET
    /**
     * Getcurlgetoptions.
     * @param string $url
     * @param mixed $includeauthcookie
     * @return mixed
     */
    private function getcurlgetoptions($url, $includeauthcookie = false) {

        $headers = [
            'Accept: application/json, application/vnd.php.serialized, application/x-www-form-urlencoded, '
                .'application/xml, multipart/form-data, text/xml',
        ];

        $ret = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POST => false,
            CURLOPT_SSL_VERIFYPEER => false,
        ] + $this->curldefaults;

        if ($includeauthcookie) {
            $ret[CURLOPT_COOKIE] = $this->GetCookieHeader();
        }

        return $ret;
    }

    // *****************************************************************************
    // return the standard set of curl options for a PUT
    /**
     * Getcurlputoptions.
     * @param string $url
     * @param object $data
     * @param mixed $includeauthcookie
     * @return mixed
     */
    private function getcurlputoptions($url, $data, $includeauthcookie = false ) {
        $ret = [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => 'PUT',
            CURLOPT_HTTPHEADER => [
                'Content-Length: '.strlen($data),
                'Accept: application/json, application/vnd.php.serialized, application/x-www-form-urlencoded, '
                    .'application/xml, multipart/form-data, text/xml',
            ],
            CURLOPT_POSTFIELDS => $data,
            CURLOPT_SSL_VERIFYPEER => false,
        ] + $this->curldefaults;

        if ($includeauthcookie) {
            $ret[CURLOPT_COOKIE] = $this->GetCookieHeader();
        }

        return $ret;
    }

    // *****************************************************************************
    // return the standard set of curl options for a DELETE
    /**
     * Getcurldeleteoptions.
     * @param string $url
     * @param mixed $includeauthcookie
     * @return mixed
     */
    private function getcurldeleteoptions($url, $includeauthcookie = false ) {
        $ret = [
            CURLOPT_URL => $url,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json, application/vnd.php.serialized, application/x-www-form-urlencoded, '
                    .'application/xml, multipart/form-data, text/xml'],
            CURLOPT_CUSTOMREQUEST => 'DELETE',
            CURLOPT_SSL_VERIFYPEER => false,
        ] + $this->curldefaults;

        if ($includeauthcookie) {
            $ret[CURLOPT_COOKIE] = $this->GetCookieHeader();
        }

        return $ret;
    }

    // *****************************************************************************
    // return false if we're logged in
    /**
     * Verifyunconnected.
     * @param mixed $caller
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    private function verifyunconnected($caller) {
        if ($this->status != self::RemoteAPI_status_unconnected) {
            return false;
        }
        return true;
    }

    // *****************************************************************************
    // return false if we're not logged in
    /**
     * Verifyloggedin.
     * @param mixed $caller
     * @return bool
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    private function verifyloggedin($caller) {
        if ($this->status != self::RemoteAPI_status_loggedin) {
            return false;
        }
        return true;
    }

    // *****************************************************************************
    // replace these 'resourceTypes' with the names of your resourceTypes
    /**
     * Verifyvalidresourcetype.
     * @param mixed $resourcetype
     * @return bool
     */
    private function verifyvalidresourcetype($resourcetype ) {

        switch ($resourcetype) {
            case 'node':
            case 'user':
            case 'thingy':
                return true;
            default:
return false;
        }
    }

    // *****************************************************************************
    // Perform the common logic for performing an HTTP request with cURL
    // return an object with 'response', 'error' and 'info' fields.
    /**
     * Curlhttprequest.
     * @param mixed $caller
     * @param string $url
     * @param mixed $method
     * @param object $data
     * @param mixed $includeauthcookie
     * @param mixed $includecsrftoken
     * @return mixed
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    private function curlhttprequest($caller, $url, $method, $data, $includeauthcookie = false, $includecsrftoken = false ) {

        $ch = curl_init();    // Create curl resource.
        switch ($method) {
            case 'POST': {
                $options = $this->GetCurlPostOptions($url, $data, $includeauthcookie, $includecsrftoken);
                break;
            }
            case 'GET': {
                $options = $this->GetCurlGetOptions($url, $includeauthcookie);
                if (strpos($url, '?') !== false) {
                    $url = $url.'&'.$data;
                } else {
                    $url = $url.'?'.$data;
                }
                break;
            }
            case 'PUT': {
                $options = $this->GetCurlPutOptions($url, $data, $includeauthcookie);
                break;
            }

            case 'DELETE': {
                $options = $this->GetCurlDeleteOptions($url, $includeauthcookie);
                break;
            }
            default:
                return null;
        }

        $options[CURLOPT_HEADER] = 1;

        curl_setopt_array($ch, $options);

        // I had to do this as my hosting provider had dns cache issues.
        gethostbyname(parse_url($url,  PHP_URL_HOST));

        $ret = new stdClass;
        $ret->response_raw = curl_exec($ch);
        // According to: https://www.w3.org/Protocols/rfc2616/rfc2616-sec6.html
        // headers and content are separated by double CRLF.
        $parts = explode("\r\n\r\n", $ret->response_raw);

        if (count($parts) == 2) {
            // Headers and body.
            list($headers, $body) = $parts;
        } else {
            // Only headers, no body.
            $parts[1] = '';
            list($headers, $body) = $parts;
        }

        // Break up the header data into its respective parts per line. This creates
        // two arrays, one with all the keys, and the other with all the values.
        preg_match_all("/(.*?): (.*?)\r\n/", $headers, $matches);

        // Make a keyed array of headers.
        $ret->headers = array_combine($matches[1], $matches[2]);

        // The only header that needs to be digested from here is Set-Cookie.
        if (isset($ret->headers['Set-Cookie'])) {
            // TODO: according to: http://tools.ietf.org/html/rfc6265#section-4.1.2
            // TODO: there's a minor risk of a server returning multiple set-cookie
            // TODO: headers. This probably won't take place in a drupal context, but
            // TODO: this method of handling might need to be refactored.
            // digest all the cookie details into key and value arrays.
            preg_match_all("/(.*?)=(.*?)(?:;|,(?!\s))/", $ret->headers['Set-Cookie'], $matches);

            // Combine the cookie details into a keyed array of values.
            $ret->headers['Set-Cookie'] = array_combine($matches[1], $matches[2]);

        }
        $ret->response_raw = $body;    // Echo "'".$ret->response."'";.

        $ret->body      = $body;
        $ret->error     = curl_error($ch);
        $ret->info      = curl_getinfo($ch);

        curl_close($ch);

        if (function_exists('debug_trace')) {
            debug_trace("Drupal call for {$caller} : {$url} => {$ret->info['http_code']} ", TRACE_DEBUG_FINE);
        }

        if ($ret->info['http_code'] == 200 || $ret->info['http_code'] == 406) {
            if ($ret->info['content_type'] == 'application/json') {
                $ret->response = json_decode($ret->response_raw);
            } else if (preg_match('/text\\/xml|application\\/xml/', $ret->info['content_type'])) {
                $ret->response = simplexml_load_string($ret->response_raw);
            } else if ($ret->info['content_type'] == 'application/vnd.php.serialized') {
                $ret->response = unserialize($ret->response_raw);
            }
        }

        return $ret;
    }

    // *****************************************************************************
    // Connect: uses the cURL library to handle system connect
    /**
     * Connect.
     * @return mixed
     */
    public function connect() {

        $callerid = 'RemoteAPI->Connect';
        if (!$this->VerifyLoggedIn($callerid)) {
            if (function_exists('debug_trace')) {
                debug_trace("Connect Error: Could not check is logged in", TRACE_DEBUG_FINE);
            }
            return null; // Error.
        }

        // First lets get CSRF Token from services.
        $this->CSRFToken = $this->GetCSRFToken();

        if ($this->drupalversion < 8) {
            $url = $this->endpoint_uri.'/system/connect';
            $ret = $this->CurlHttpRequest($callerid, $url, 'POST', "", true, true);
        } else {
            $url = $this->host_uri.'/system/connect?_format=json';
            $ret = $this->CurlHttpRequest($callerid, $url, 'GET', "", true, true);
        }

        if ($ret->info['http_code'] != 200) {
            return null;
        } else {
            if ($this->drupalversion < 8) {
                return $ret->response;
            } else {
                // Target is a straight flat object, width attributes=>values pairs.
                $extracted = self::drupal8_extract($ret->response[0]);
                return $extracted;
            }
        }
    }

    // *****************************************************************************
    // Login: uses the cURL library to handle login
    /**
     * Login.
     * @param string $username
     * @param mixed $password
     * @param mixed $debug
     * @return mixed
     */
    public function login($username, $password, &$debug = null) {

        $callerid = 'RemoteAPI->Login';

        if (!$this->VerifyUnconnected($callerid)) {
            $debug = "there is an active connection.";
            return null; // Error.
        }

        if ($this->drupalversion < 8) {
            $url = $this->endpoint_uri.'/user/login';
            $data = ['name' => $username, 'username' => $username, 'password' => $password, 'pass' => $password];
            $data = http_build_query($data, '', '&');
            // Get a CSRF Token for login to be able to login multiple times without logging out.
            $this->CSRFToken = $this->GetCSRFToken();

            $ret = $this->CurlHttpRequest($callerid, $url, 'POST', $data, false, true);
            if ($ret->info['http_code'] == 200) {
                // Success !
                $this->sessid  = $ret->response->sessid;
                $this->session = $ret->response->session_name;
                $this->status = self::RemoteAPI_status_loggedin;
                // Update the CSRF Token after successful login.
                $this->CSRFToken = $this->GetCSRFToken();
            } else {
                $debug = "Invalid response code from remote : {$ret->info['http_code']}";
            }
        } else {
            $url = $this->host_uri.'/user/login?_format=json';
            $data = ['name' => $username, 'pass' => $password];
            $data = json_encode($data);
            $ret = $this->CurlHttpRequest($callerid, $url, 'POST', $data, false, false);
            if ($ret->info['http_code'] == 200) {
                $this->CSRFToken = $ret->response->csrf_token;

                $this->session = array_keys($ret->headers['Set-Cookie'])[0];
                $this->sessid = $ret->headers['Set-Cookie'][$this->session];
                $this->status = self::RemoteAPI_status_loggedin;
                // TODO: there is a logout token as well, figure out what it does!
                $this->logoutToken = $ret->response->logout_token;
            }
        }
        // Return true if the query was successful, false otherwise.
        return ($ret->info['http_code'] == 200);

    }

    // *****************************************************************************
    // Logout: uses the cURL library to handle logout
    /**
     * Logout.
     * @param mixed $error
     * @return mixed
     */
    public function logout(&$error = null) {

        $callerid = 'RemoteAPI->Logout';
        if (!$this->VerifyLoggedIn($callerid)) {
            return null; // Error.
        }

        if ($this->drupalversion < 8) {
            $url = $this->endpoint_uri.'/user/logout';
        } else {
            $url = $this->host_uri.'/user/logout?token='.$this->logoutToken.'&_format=json';
        }
        // Get a CSRF Token for login to be able to login multiple times without logging out.
        $this->CSRFToken = $this->GetCSRFToken();

        $ret = $this->CurlHttpRequest($callerid, $url, 'POST', null, true, true);

        if ($ret->info['http_code'] != 200) {
            if (!empty($ret->error)) {
                $error = print_r($ret, true).PHP_EOL;
            }

            // Confirm local logout.
            $this->status = self::RemoteAPI_status_unconnected;
            $this->sessid  = '';
            $this->session = '';
            $this->CSRFToken = '';
            $this->logoutToken = '';
            return null;
        } else {
            $this->status = self::RemoteAPI_status_unconnected;
            $this->sessid  = '';
            $this->session = '';
            $this->CSRFToken = '';
            $this->logoutToken = '';
            return true; // Success!
        }
    }

    // **************************************************************************
    // Get the moodlesso settings from the endpoint operation on a resource type using cURL.
    // Return an array of resource descriptions, or null if an error occurs
    /**
     * Settings.
     * @param array $options
     * @param mixed $debug
     * @return mixed
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function settings($options = null, &$debug = null) {

        $callerid = 'RemoteAPI->Settings';

        $url = $this->endpoint_uri;

        $ret = $this->CurlHttpRequest($callerid, $url, 'GET', null, true);

        $debug = $ret;

        if ($ret->info['http_code'] <> 200 && $ret->info['http_code'] <> 406) {
            return false;
        }
        return $ret->response;
    }

    // **************************************************************************
    // perform an 'Index' operation on a resource type using cURL.
    // Return an array of resource descriptions, or null if an error occurs
    /**
     * Index.
     * @param mixed $resourcetype
     * @param array $options
     * @param mixed $debug
     * @return mixed
     */
    public function index($resourcetype, $options = null, &$debug = null) {

        $callerid = 'RemoteAPI->Index';
        if (!$this->VerifyLoggedIn($callerid)) {
            if (function_exists('debug_trace')) {
                debug_trace("$callerid : Not logged in");
            }
            return null; // Login error.
        }

        if ($this->drupalversion < 8) {
            $url = $this->endpoint_uri.'/'.$resourcetype.$options;
        } else {
            $url = $this->host_uri.'/entity/index/'.$resourcetype.$options.'&_format=json';
        }

        $ret = $this->CurlHttpRequest($callerid, $url, 'GET', null, true);
        $debug = $ret;

        return $ret->response;
    }

    // *****************************************************************************
    // create a new resource of the named type given an array of data, using cURL
    /**
     * Create.
     * @param mixed $resourcetype
     * @param mixed $resourcedata
     * @return mixed
     */
    public function create($resourcetype, $resourcedata ) {

        $callerid = 'RemoteAPI->Create: "'.$resourcetype;
        if (!$this->VerifyLoggedIn( $callerid )) {
            return null; // Error.
        }
        if (!$this->VerifyValidResourceType($resourcetype)) {
            return null;
        }

        $url = $this->endpoint_uri.'/'.$resourcetype;
        $data = http_build_query($resourcedata, '', '&');
        $ret = $this->CurlHttpRequest($callerid, $url, 'POST', $data, true);
        return $ret->response;
    }

    // **************************************************************************
    // perform a 'GET' operation on the named resource type and id using cURL.
    /**
     * Get.
     * @param mixed $resourcetype
     * @param int $resourceid
     * @return mixed
     */
    public function get($resourcetype, $resourceid ) {

        $callerid = 'RemoteAPI->Get: "'.$resourcetype.'/'.$resourceid.'"';
        if (!$this->VerifyLoggedIn( $callerid )) {
            return null; // Error.
        }
        if (!$this->VerifyValidResourceType($resourcetype)) {
            return null;
        }

        $url = $this->endpoint_uri.'/'.$resourcetype.'/'.$resourceid;
        $ret = $this->CurlHttpRequest($callerid, $url, 'GET', null, true);
        return $ret->response;
    }

    // *****************************************************************************
    // update a resource given the resource type and updating array, using cURL.
    /**
     * Update.
     * @param mixed $resourcetype
     * @param mixed $resourcedata
     * @return mixed
     */
    public function update($resourcetype, $resourcedata ) {

        $callerid = 'RemoteAPI->Update: "'.$resourcetype;
        if (!$this->VerifyLoggedIn( $callerid )) {
            return null; // Error.
        }
        if (!$this->VerifyValidResourceType($resourcetype)) {
            return null;
        }
        if (!isset($resourcedata['data']['id'])) {
            return null;
        }

        $url = $this->endpoint_uri.'/'.$resourcetype.'/'.$resourcedata['data']['id'];
        $data = http_build_query($resourcedata, '', '&');
        $ret = $this->CurlHttpRequest($callerid, $url, 'PUT', $data, true);
        return $ret->response;
    }

    // *****************************************************************************
    // perform a 'DELETE' operation on the named resource type and id using cURL
    /**
     * Delete.
     * @param mixed $resourcetype
     * @param int $resourceid
     * @return mixed
     */
    public function delete($resourcetype, $resourceid ) {

        $callerid = 'RemoteAPI->Delete: "'.$resourcetype;
        if (!$this->VerifyLoggedIn( $callerid )) {
            return null; // Error.
        }
        if (!$this->VerifyValidResourceType($resourcetype)) {
            return null;
        }

        $url = $this->endpoint_uri.'/'.$resourcetype.'/'.$resourceid;
        $ret = $this->CurlHttpRequest($callerid, $url, 'DELETE', null, true);
        return $ret->response;
    }

    /**
     * Extracts object field from internal array and value structure.
     */
    public static function drupal8_extract($drupaluserinfo) {

        $drupaluser = new StdClass;
        foreach ($drupaluserinfo as $key => $struct) {
            if (empty($struct)) {
                $drupaluser->$key = '';
            } else {
                if (empty($struct[0]->value)) {
                    // Not a parsable field.
                    continue;
                }
                if (isset($struct[0]->format)) {
                    // Is likely a date.
                    $drupaluser->$key = strtotime($struct[0]->value);
                } else if (count($struct) == 1) {
                    $drupaluser->$key = $struct[0]->value;
                } else {
                    $valuearray = [];
                    foreach ($struct as $st) {
                        $valuearray[] = $st->value;
                    }
                    $drupaluser->$key = implode(',', $valuearray);
                }
            }
        }

        return $drupaluser;
    }

}
// End of RemoteAPI object definition using cURL and not Drupal API.

