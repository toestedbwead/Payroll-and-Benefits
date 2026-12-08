<?php

require_once __DIR__ . '/../app/Services/PayrollPayslipTokenVerifier.php';

function assertPayslipToken(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function encodeJwtSegment(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function signJwt(array $claims, OpenSSLAsymmetricKey $privateKey): string
{
    $header = encodeJwtSegment(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $body = encodeJwtSegment(json_encode($claims, JSON_THROW_ON_ERROR));
    $input = $header . '.' . $body;
    if (!openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('JWT test signing failed.');
    }
    return $input . '.' . encodeJwtSegment($signature);
}

$keyOptions = [
    'private_key_type' => OPENSSL_KEYTYPE_RSA,
    'private_key_bits' => 2048,
];
$opensslConfig = getenv('OPENSSL_CONF');
if ($opensslConfig === false && PHP_OS_FAMILY === 'Windows') {
    $candidateConfig = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . 'extras' . DIRECTORY_SEPARATOR . 'ssl' . DIRECTORY_SEPARATOR . 'openssl.cnf';
    if (is_file($candidateConfig)) {
        $keyOptions['config'] = $candidateConfig;
    }
}
$privateKey = openssl_pkey_new($keyOptions);
if (!$privateKey instanceof OpenSSLAsymmetricKey) {
    throw new RuntimeException('OpenSSL RSA support is required for token tests.');
}
openssl_pkey_export($privateKey, $privatePem);
$publicPem = openssl_pkey_get_details($privateKey)['key'];
putenv('PAYROLL_PAYSLIP_JWT_ISSUER=https://identity.example.test');
putenv('PAYROLL_PAYSLIP_JWT_AUDIENCE=payroll-api');
putenv('PAYROLL_PAYSLIP_JWT_PUBLIC_KEY=' . $publicPem);

$now = time();
$claims = [
    'iss' => 'https://identity.example.test',
    'aud' => ['payroll-api'],
    'iat' => $now,
    'exp' => $now + 300,
    'employee_code' => 'EMP-2026-2796',
];
$verifier = new PayrollPayslipTokenVerifier();
assertPayslipToken(
    $verifier->verify(signJwt($claims, $privateKey)) === 'EMP-2026-2796',
    'A correctly signed short-lived token must return the employee code.'
);

$wrongAudience = $claims;
$wrongAudience['aud'] = 'another-api';
try {
    $verifier->verify(signJwt($wrongAudience, $privateKey));
    throw new RuntimeException('Tokens for a different audience must be rejected.');
} catch (InvalidArgumentException) {
}

$expired = $claims;
$expired['iat'] = $now - 700;
$expired['exp'] = $now - 100;
try {
    $verifier->verify(signJwt($expired, $privateKey));
    throw new RuntimeException('Expired tokens must be rejected.');
} catch (InvalidArgumentException) {
}

try {
    $verifier->verify('not.a.jwt');
    throw new RuntimeException('Malformed tokens must be rejected.');
} catch (InvalidArgumentException) {
}

fwrite(STDOUT, "Payroll payslip token verifier tests passed.\n");
