<?php
/**
 * 17Track courier-tracking integration (api.17track.net, Track API v2.2).
 * Used by the Track login's "Update Tracking" modal to let staff test a
 * tracking/AWB number they've just typed in and see the courier's own
 * current status, without leaving the page.
 *
 * 17Track requires a number to be registered once before gettrackinfo will
 * return anything for it — checkTracking() does both steps in one call,
 * treating an "already registered" rejection from /register as success
 * (not a real error) since re-checking an existing tracking number is the
 * normal case here, not a one-time registration.
 */
class Track17Service {
    private $apiKey;
    private $base = 'https://api.17track.net/track/v2.2';

    public function __construct() {
        $this->apiKey = $_ENV['TRACK17_API_KEY'] ?? '';
        if (empty($this->apiKey)) {
            throw new Exception('17Track API key not configured');
        }
    }

    // Courier names as entered freehand in the "Courier Name" field, mapped
    // to their 17Track numeric carrier code — every entry here is EVERY
    // India-registered carrier (_country_iso === "IN") in 17Track's own full
    // catalogue (res.17track.net/asset/carrier/info/carrier.all.json, 3,681
    // carriers total, 93 of them India-based), pulled and verified directly
    // on 2026-12-29, plus a few international couriers (FedEx/Aramex/TNT)
    // Indian exporters sometimes use. Many Indian domestic AWB numbers don't
    // follow a globally recognizable format, so 17Track's auto-detection
    // alone often fails with "Carrier cannot be detected" — passing the
    // carrier code explicitly (matched by substring against this list, ordered
    // longest-name-first so e.g. "MyDTDC" doesn't get matched as "DTDC") fixes
    // that whenever the courier is one 17Track actually tracks. A courier not
    // in 17Track's catalogue at all (e.g. VRL Logistics — confirmed absent
    // from the full list) will still fail to auto-detect; nothing to map it to.
    private static $carrierCodesByName = [
        'atc logistical solutions pvt. ltd'        => 100769,
        'e-com shipping solutions (p) ltd'         => 100525,
        'integrated couriers & logistics'          => 101059,
        'pavan courier service pvt. ltd.'          => 100697,
        'atlantic international express'           => 100828,
        'shree mahavir express services'           => 100603,
        'shree nandan courier limited'             => 100620,
        'fast express cargo pvt. ltd'              => 100870,
        'bombax logistics pvt. ltd.'               => 100823,
        'jetline couriers pvt. ltd'                => 100625,
        'the professional couriers'                => 100279,
        'united worldwide couriers'                => 101444,
        'air star xpress couriers'                 => 100713,
        'goodluck courier service'                 => 100624,
        'shree mahalabali express'                 => 100696,
        'madhur courier services'                  => 100710,
        'shree tirupati courier'                   => 100347,
        'gms worldwide express'                    => 100953,
        'amazon shipping (in)'                     => 100417,
        'shree maruti courier'                     => 100357,
        'akash ganga courier'                      => 100705,
        'grand slam express'                       => 100156,
        'blue dart express'                        => 100055,
        'deliverysolutions'                        => 101254,
        'first fly express'                        => 100990,
        'ithink logistics'                         => 100437,
        'jupiter services'                         => 100871,
        'khubani air pack'                         => 100954,
        'megacity courier'                         => 100952,
        'smartr logistics'                         => 100567,
        'airways courier'                          => 100716,
        'bombino express'                          => 100193,
        'bue sky courier'                          => 100707,
        'pacific express'                          => 101298,
        'pushpak courier'                          => 101100,
        'starex logistic'                          => 100635,
        'supreme express'                          => 100715,
        'franch express'                           => 100602,
        'sahara express'                           => 100935,
        'fps logistics'                            => 100234,
        'icc worldwide'                            => 100893,
        'ocs ana group'                             => 100286,
        'ondot courier'                            => 100501,
        'rayspeed asia'                            => 101367,
        'daily xpress'                             => 101058,
        'ecom express'                             => 100099,
        'm5 continent'                             => 101299,
        'mark express'                             => 100606,
        'speed & safe'                             => 100908,
        'tej couriers'                             => 100912,
        'nimbus post'                              => 100460,
        'shreeanjani'                              => 100530,
        'spicexpress'                              => 100907,
        'yes courier'                              => 100711,
        'india post'                               => 9021,
        'maruti air'                               => 100735,
        'safexpress'                               => 100683,
        'shiprocket'                               => 100662,
        'st courier'                               => 100604,
        'tciexpress'                               => 100824,
        'xpressbees'                               => 100101,
        'delhivery'                                => 100060,
        'dnx cargo'                                => 100714,
        'rapidshyp'                                => 101578,
        'shadowfax'                                => 100102,
        'shipagent'                                => 101515,
        'airwings'                                 => 100794,
        'shipways'                                 => 101539,
        'vamaship'                                 => 100403,
        'vl cargo'                                 => 101500,
        '1strack'                                  => 100905,
        'flyking'                                  => 100937,
        'getgive'                                  => 101189,
        'holisol'                                  => 100840,
        'lexship'                                  => 100898,
        'trackon'                                  => 100180,
        'xportel'                                  => 101320,
        'bhpost'                                   => 100848,
        'dotzot'                                   => 100188,
        'mudita'                                   => 100605,
        'mydtdc'                                   => 101366,
        'pickrr'                                   => 100508,
        'rivigo'                                   => 100665,
        'spoton'                                   => 100700,
        'xindus'                                   => 100991,
        'aramex'                                   => 100006,
        'ekart'                                    => 100056,
        'movin'                                    => 100951,
        'one-x'                                    => 100934,
        'swift'                                    => 100499,
        'valmo'                                    => 101198,
        'fedex'                                    => 100003,
        'dtdc'                                     => 100069,
        'gati'                                     => 100717,
        'tccs'                                     => 101295,
        'tnt'                                      => 100004,
    ];

    /** Best-guess 17Track carrier code for a freehand courier name, or null. */
    private function guessCarrierCode(?string $courierName): ?int {
        if (!$courierName) return null;
        $needle = strtolower(trim($courierName));
        if ($needle === '') return null;
        foreach (self::$carrierCodesByName as $name => $code) {
            if (strpos($needle, $name) !== false) {
                return $code;
            }
        }
        return null;
    }

    /**
     * Registers the number (ignored if already registered) then fetches its
     * current tracking info. $courierName (optional, the freehand "Courier
     * Name" field already saved for this invoice) is matched against known
     * carriers to help 17Track detect couriers whose number format alone
     * isn't recognizable — omit it to rely on auto-detection only.
     * $carrierCode, when given (the exact 17Track carrier id picked from the
     * Carrier dropdown), always takes priority over guessing from
     * $courierName — this is the explicit, user-picked equivalent of
     * choosing a carrier in 17Track's own "Add number" admin UI.
     * $tag, when given (the TP invoice number), is sent to 17Track as the
     * number's tag so it shows up labelled the same way in their own
     * dashboard, for debugging/cross-reference.
     * $param, when given, is 17Track's carrier-required "extra" value some
     * carriers need alongside the tracking number itself to register it at
     * all — per 17Track's own v2.2 docs this is a single free-text string
     * whose expected content depends on the carrier (a destination postal
     * code, the last 4 digits of a phone number, or a carrier-specific
     * prefixed code like "FR-1000AA" for PostNL). Confirmed necessary
     * 2026-12-29: "Franch Express" rejected registration with "The 'param'
     * field is required for this tracking. Please provide postal code."
     * until a postal code was supplied here.
     * @return array ['success' => bool, 'message' => string, 'status' => string|null,
     *                 'status_label' => string|null, 'latest_event' => array|null,
     *                 'events' => array, 'carrier_name' => string|null]
     */
    public function checkTracking($number, ?string $courierName = null, ?int $carrierCode = null, ?string $tag = null, ?string $param = null) {
        $number = trim($number);
        if ($number === '') {
            return ['success' => false, 'message' => 'No tracking number given.'];
        }

        $carrierCode = $carrierCode ?? $this->guessCarrierCode($courierName);
        $registerItem = ['number' => $number];
        if ($carrierCode !== null) {
            $registerItem['carrier'] = $carrierCode;
        }
        if ($tag !== null && trim($tag) !== '') {
            $registerItem['tag'] = trim($tag);
        }
        if ($param !== null && trim($param) !== '') {
            $registerItem['param'] = trim($param);
        }

        $reg = $this->request('/register', [$registerItem]);
        if (!$reg['success']) {
            return ['success' => false, 'message' => 'Could not register this number: ' . $reg['message']];
        }
        // A request-level success (HTTP 200, code 0) can still carry this
        // specific number in data.rejected (e.g. "carrier cannot be
        // detected", "quota is not enough") — that's a real failure unless
        // it's simply already-registered, the normal case for a re-check.
        $regRejectedMsg = $reg['data']['data']['rejected'][0]['error']['message'] ?? null;
        if ($regRejectedMsg !== null && !$this->isAlreadyRegistered($reg)) {
            return ['success' => false, 'message' => 'Could not register this number: ' . $regRejectedMsg];
        }

        $infoItem = ['number' => $number];
        if ($carrierCode !== null) {
            $infoItem['carrier'] = $carrierCode;
        }
        $info = $this->request('/gettrackinfo', [$infoItem]);
        if (!$info['success']) {
            return ['success' => false, 'message' => $info['message']];
        }

        $accepted = $info['data']['data']['accepted'][0] ?? null;
        $rejected = $info['data']['data']['rejected'][0] ?? null;
        if (!$accepted) {
            $msg = $rejected['error']['message'] ?? 'No tracking data found yet for this number — the courier may not have scanned it yet.';
            return ['success' => false, 'message' => $msg];
        }

        $trackInfo = $accepted['track_info'] ?? [];
        $latestStatus = $trackInfo['latest_status'] ?? [];
        $latestEvent  = $trackInfo['latest_event'] ?? null;

        $events = [];
        foreach (($trackInfo['tracking']['providers'] ?? []) as $provider) {
            foreach (($provider['events'] ?? []) as $ev) {
                $events[] = [
                    'time'        => $ev['time_iso'] ?? ($ev['time_utc'] ?? null),
                    'description' => $ev['description'] ?? '',
                    'location'    => $ev['location'] ?? '',
                ];
            }
        }

        return [
            'success'      => true,
            'message'      => 'OK',
            'status'       => $latestStatus['status'] ?? null,
            'status_label' => $this->statusLabel($latestStatus['status'] ?? null),
            'carrier_name' => $trackInfo['tracking']['providers'][0]['provider']['name'] ?? null,
            'latest_event' => $latestEvent ? [
                'time'        => $latestEvent['time_iso'] ?? ($latestEvent['time_utc'] ?? null),
                'description' => $latestEvent['description'] ?? '',
                'location'    => $latestEvent['location'] ?? '',
            ] : null,
            'events' => $events,
        ];
    }

    private function isAlreadyRegistered($reg) {
        $rejected = $reg['data']['data']['rejected'][0]['error']['message'] ?? '';
        return stripos($rejected, 'already') !== false || stripos($rejected, 'registered') !== false;
    }

    private function statusLabel($status) {
        $labels = [
            'NotFound'           => 'Not Found Yet',
            'InfoReceived'       => 'Info Received',
            'InTransit'          => 'In Transit',
            'Expired'            => 'Expired (No Update)',
            'AvailableForPickup' => 'Available For Pickup',
            'OutForDelivery'     => 'Out For Delivery',
            'DeliveryFailure'    => 'Delivery Failed',
            'Delivered'          => 'Delivered',
            'Exception'          => 'Exception',
        ];
        return $labels[$status] ?? ($status ?: 'Unknown');
    }

    private function request($path, array $body) {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                '17token: ' . $this->apiKey,
            ],
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        // Local XAMPP/Windows PHP often has no trusted CA bundle configured
        // for cURL — point at the bundle already shipped in shared/ for
        // exactly this (see TpOrderAgentService.php). Harmless where the
        // system CA store is already fine (e.g. production).
        $caBundle = __DIR__ . '/cacert.pem';
        if (is_file($caBundle)) {
            curl_setopt($ch, CURLOPT_CAINFO, $caBundle);
        }
        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($curlError) {
            return ['success' => false, 'message' => "cURL error: $curlError", 'data' => null];
        }

        $data = json_decode($response, true);
        if ($httpCode >= 200 && $httpCode < 300 && ($data['code'] ?? -1) === 0) {
            return ['success' => true, 'message' => 'OK', 'data' => $data];
        }

        $errorMessage = $data['data']['rejected'][0]['error']['message']
            ?? ($data['message'] ?? "HTTP $httpCode");
        return ['success' => false, 'message' => $errorMessage, 'data' => $data];
    }
}
