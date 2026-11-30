<?php
declare(strict_types=1);
require_once __DIR__ . '/../config/bootstrap.php';

$svc = \App\Services\Security\ProxyTrustService::class;
if (!class_exists($svc)) { echo "FAIL: class missing\n"; exit(1); }
function assert_eq($a,$b,$msg){ if($a!==$b){ echo "FAIL $msg ".var_export($a,true)." vs ".var_export($b,true)."\n"; exit(1);} echo "PASS $msg\n"; }
// spoof xhttpsy must be false even with trusted proxy
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'xhttpsy'];
assert_eq($svc::isHttps($server,'10.0.0.1'), false, 'xhttpsy strict false');
// strict https true
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'https'];
assert_eq($svc::isHttps($server,'10.0.0.1'), true, 'https true');
// comma list https, http -> right-most (nearest hop) token wins (P1-9)
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'https, http'];
assert_eq($svc::isHttps($server,'10.0.0.1'), false, 'comma https,http rightmost http');
// non-trusted remote -> false even with https header
$server = ['REMOTE_ADDR'=>'1.2.3.4','HTTP_X_FORWARDED_PROTO'=>'https'];
assert_eq($svc::isHttps($server,'10.0.0.1'), false, 'non-trusted false');
// parse
assert_eq($svc::parseTrustedProxies('127.0.0.1, ::1 ,'), ['127.0.0.1','::1'], 'parse trim');
// isTrusted
assert_eq($svc::isTrustedProxy('10.0.0.1',['10.0.0.1']), true, 'isTrusted true');
assert_eq($svc::isTrustedProxy('1.1.1.1',['10.0.0.1']), false, 'isTrusted false');
// CIDR ranges (Cloudflare edge must match its published ranges)
assert_eq($svc::isTrustedProxy('104.16.5.6',['104.16.0.0/13']), true, 'cidr /13 true');
assert_eq($svc::isTrustedProxy('103.21.245.10',['103.21.244.0/22']), true, 'cidr /22 true');
assert_eq($svc::isTrustedProxy('1.1.1.1',['104.16.0.0/13']), false, 'cidr outside false');
assert_eq($svc::isTrustedProxy('2001:db8::1',['2001:db8::/32']), true, 'cidr v6 true');
assert_eq($svc::isTrustedProxy('::1',['127.0.0.1/32']), false, 'cidr family mismatch false');
assert_eq($svc::isTrustedProxy('10.0.0.1',['10.0.0.0/33']), false, 'cidr bad prefix false');
// trusted-via-CIDR remote may use forwarded proto
$server = ['REMOTE_ADDR'=>'104.16.5.6','HTTP_X_FORWARDED_PROTO'=>'https'];
assert_eq($svc::isHttps($server,'104.16.0.0/13'), true, 'https via cidr true');
// --- clientIp: nearest untrusted proxy hop (P1-9) ---
putenv('TRUSTED_PROXIES=10.0.0.1,10.0.0.2');
// non-trusted remote: forwarding headers are ignored entirely
assert_eq($svc::clientIp('1.2.3.4', ['9.9.9.9'], null), '1.2.3.4', 'clientIp untrusted remote ignores xff');
// trusted remote: right-most untrusted token wins
assert_eq($svc::clientIp('10.0.0.1', ['1.2.3.4', '203.0.113.9'], null), '203.0.113.9', 'clientIp rightmost untrusted');
// spoofed left-most value cannot win with a real chain behind the proxy
assert_eq($svc::clientIp('10.0.0.1', ['9.9.9.9', '198.51.100.4', '10.0.0.2'], null), '198.51.100.4', 'clientIp ignores spoofed leftmost');
// trusted remote + all tokens trusted -> left-most token
assert_eq($svc::clientIp('10.0.0.1', ['203.0.113.9', '10.0.0.2'], null), '203.0.113.9', 'clientIp all trusted leftmost');
// CF-Connecting-IP honoured from a trusted remote
assert_eq($svc::clientIp('10.0.0.1', [], '198.51.100.7'), '198.51.100.7', 'clientIp cf from trusted remote');
// CF-Connecting-IP ignored from a non-trusted remote
assert_eq($svc::clientIp('1.2.3.4', [], '198.51.100.7'), '1.2.3.4', 'clientIp cf ignored from untrusted remote');
// IPv6 processed correctly
putenv('TRUSTED_PROXIES=::1');
assert_eq($svc::clientIp('::1', ['1.2.3.4', '2001:db8::1'], null), '2001:db8::1', 'clientIp ipv6');
putenv('TRUSTED_PROXIES=10.0.0.1,10.0.0.2');
// empty xff falls back to remote
assert_eq($svc::clientIp('10.0.0.1', [], null), '10.0.0.1', 'clientIp empty xff falls back');
// non-IP REMOTE_ADDR degrades to the documented sentinel
assert_eq($svc::clientIp('', [], null), '0.0.0.0', 'clientIp invalid remote -> 0.0.0.0');

// --- isHttps: right-most XFP token wins (P1-9) ---
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'https, http'];
assert_eq($svc::isHttps($server,'10.0.0.1'), false, 'xfp rightmost http wins');
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'http, https'];
assert_eq($svc::isHttps($server,'10.0.0.1'), true, 'xfp rightmost https wins');
$server = ['REMOTE_ADDR'=>'10.0.0.1','HTTP_X_FORWARDED_PROTO'=>'https, bogus, https'];
assert_eq($svc::isHttps($server,'10.0.0.1'), true, 'xfp rightmost valid token wins');
// --- get_client_ip() delegation + TRUST_PROXY_HEADERS opt-out ---
require_once MONITORS_BASE_DIR . '/app/Support/functions.php';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.9';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '';
putenv('TRUST_PROXY_HEADERS=1');
assert_eq(get_client_ip(), '203.0.113.9', 'get_client_ip delegates to clientIp');
putenv('TRUST_PROXY_HEADERS=0');
assert_eq(get_client_ip(), '10.0.0.1', 'get_client_ip opt-out returns remote');
putenv('TRUST_PROXY_HEADERS=false');
assert_eq(get_client_ip(), '10.0.0.1', 'get_client_ip opt-out false returns remote');
// --- X-Real-IP: nginx installs that set only X-Real-IP (no XFF) must keep working ---
putenv('TRUST_PROXY_HEADERS=1');
putenv('TRUSTED_PROXIES=10.0.0.1');
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '';
$_SERVER['HTTP_CF_CONNECTING_IP'] = '';
$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.9';
assert_eq(get_client_ip(), '198.51.100.9', 'get_client_ip x-real-ip from trusted remote');
// X-Real-IP is ignored whenever XFF exists: a client-supplied X-Real-IP must not beat the real chain.
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.66';
$_SERVER['HTTP_X_REAL_IP'] = '9.9.9.9';
assert_eq(get_client_ip(), '203.0.113.66', 'get_client_ip ignores spoofed x-real-ip when xff present');
// Trusted X-Real-IP next to a real XFF chain is still ignored (XFF is authoritative).
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.5';
$_SERVER['HTTP_X_REAL_IP'] = '10.0.0.2';
assert_eq(get_client_ip(), '203.0.113.5', 'get_client_ip xff wins over x-real-ip');
// Untrusted remote: forged X-Real-IP is ignored entirely.
putenv('TRUSTED_PROXIES=10.0.0.1');
$_SERVER['REMOTE_ADDR'] = '1.2.3.4';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '';
$_SERVER['HTTP_X_REAL_IP'] = '9.9.9.9';
assert_eq(get_client_ip(), '1.2.3.4', 'get_client_ip ignores forged x-real-ip from untrusted remote');
unset($_SERVER['HTTP_X_REAL_IP']);
putenv('TRUST_PROXY_HEADERS');
putenv('TRUSTED_PROXIES');
echo "ALL PASS proxy_trust\n";
