<?php
/**
 * टेस्ट के लिए छोटा HTTP client (curl)।
 * - cookies खुद संभालता है (Secure cookie भी, ताकि HTTPS proxy के पीछे वाली हालत को http पर टेस्ट कर सकें)
 * - redirect खुद follow करता है (हर redirect पर नई Set-Cookie लागू)
 * - env TEST_EXTRA_HEADERS = "Header: value|Header2: value" हर request में जोड़ता है
 */
declare(strict_types=1);

function test_extra_headers(): array
{
    $raw = (string) getenv('TEST_EXTRA_HEADERS');
    if (trim($raw) === '') {
        return [];
    }
    return array_values(array_filter(array_map('trim', explode('|', $raw)), static fn($h) => strpos($h, ':') !== false));
}

final class TestHttp
{
    /** @var array<string,string> */
    public array $cookies = [];
    /** @var list<string> सभी Set-Cookie header (जांच के लिए) */
    public array $setCookieLines = [];
    public array $extraHeaders = [];

    public function __construct(public string $base, array $extraHeaders = [])
    {
        $this->base = rtrim($base, '/');
        $this->extraHeaders = array_merge(test_extra_headers(), $extraHeaders);
    }

    /**
     * @return array{code:int, body:string, headers:string, url:string, content_type:string, json:mixed}
     */
    public function req(string $method, string $path, $data = null, array $opt = []): array
    {
        $url = preg_match('#^https?://#', $path) ? $path : $this->base . '/' . ltrim($path, '/');
        $follow = $opt['follow'] ?? true;
        for ($hop = 0; $hop < 10; $hop++) {
            $headers = array_merge($this->extraHeaders, $opt['headers'] ?? [], ['Expect:']);
            if ($this->cookies) {
                $pairs = [];
                foreach ($this->cookies as $k => $v) {
                    $pairs[] = $k . '=' . $v;
                }
                $headers[] = 'Cookie: ' . implode('; ', $pairs);
            }
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 300,
                CURLOPT_FOLLOWLOCATION => false]);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if (is_array($data) && empty($opt['multipart'])) {
                    $data = http_build_query($data);
                }
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data ?? '');
            } elseif ($method !== 'GET') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            $raw = (string) curl_exec($ch);
            $info = curl_getinfo($ch);
            curl_close($ch);
            $hs = (int) $info['header_size'];
            $head = substr($raw, 0, $hs);
            $body = substr($raw, $hs);
            foreach (preg_split('/\r?\n/', $head) as $line) {
                if (stripos($line, 'Set-Cookie:') === 0) {
                    $this->setCookieLines[] = $line;
                    if (preg_match('/^Set-Cookie:\s*([^=;\s]+)=([^;]*)/i', $line, $m)) {
                        if ($m[2] === '' || $m[2] === 'deleted' || preg_match('/expires=[^;]*1970/i', $line)) {
                            unset($this->cookies[$m[1]]);
                        } else {
                            $this->cookies[$m[1]] = $m[2];
                        }
                    }
                }
            }
            $code = (int) $info['http_code'];
            if ($follow && in_array($code, [301, 302, 303, 307, 308], true) && preg_match('/^Location:\s*(\S+)/mi', $head, $lm)) {
                $loc = $lm[1];
                if (!preg_match('#^https?://#', $loc)) {
                    $p = parse_url($url);
                    $loc = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '') . $loc;
                }
                $url = $loc;
                if ($code === 303 || (($code === 301 || $code === 302) && $method === 'POST')) {
                    $method = 'GET';
                    $data = null;
                }
                continue;
            }
            return ['code' => $code, 'body' => $body, 'headers' => $head, 'url' => $url,
                'content_type' => (string) ($info['content_type'] ?? ''), 'json' => json_decode($body, true)];
        }
        throw new RuntimeException('बहुत ज्यादा redirect: ' . $url);
    }

    public function get(string $path, array $opt = []): array
    {
        return $this->req('GET', $path, null, $opt);
    }

    public static function csrf(string $html): string
    {
        return preg_match('/name="_csrf" value="([0-9a-f]+)"/', $html, $m) ? $m[1] : '';
    }

    /** पेज खोलकर उसका CSRF token लेकर फॉर्म POST */
    public function postForm(string $formPage, string $action, array $data, array $opt = []): array
    {
        $page = $this->get($formPage);
        $data['_csrf'] = self::csrf($page['body']);
        return $this->req('POST', $action, $data, $opt);
    }

    public function login(string $user, string $pass): array
    {
        return $this->postForm('login.php', 'login.php', ['login' => $user, 'password' => $pass]);
    }
}
