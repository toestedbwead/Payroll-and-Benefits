<?php

final class PayrollPayslipTokenVerifier
{
    private const MAX_TOKEN_LIFETIME = 600;

    public function verify(string $token): string
    {
        if (strlen($token) > 8192) {
            throw new InvalidArgumentException('The access token is invalid.');
        }

        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('The access token is invalid.');
        }

        [$encodedHeader, $encodedClaims, $encodedSignature] = $parts;
        $header = $this->decodeJson($encodedHeader);
        $claims = $this->decodeJson($encodedClaims);
        $signature = $this->decodeSegment($encodedSignature);
        if (($header['alg'] ?? null) !== 'RS256' || $signature === '') {
            throw new InvalidArgumentException('The access token uses an unsupported signature.');
        }

        $issuer = getenv('PAYROLL_PAYSLIP_JWT_ISSUER');
        $audience = getenv('PAYROLL_PAYSLIP_JWT_AUDIENCE');
        $publicKey = getenv('PAYROLL_PAYSLIP_JWT_PUBLIC_KEY');
        if (
            $issuer === false || trim($issuer) === ''
            || $audience === false || trim($audience) === ''
            || $publicKey === false || trim($publicKey) === ''
        ) {
            throw new RuntimeException('Payslip token verification is not configured.');
        }

        $publicKey = str_replace('\\n', "\n", $publicKey);
        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            throw new RuntimeException('The configured payslip token public key is invalid.');
        }

        $verified = openssl_verify(
            $encodedHeader . '.' . $encodedClaims,
            $signature,
            $key,
            OPENSSL_ALGO_SHA256
        );
        if ($verified !== 1) {
            throw new InvalidArgumentException('The access token signature is invalid.');
        }

        $now = time();
        $issuedAt = $claims['iat'] ?? null;
        $expiresAt = $claims['exp'] ?? null;
        $notBefore = $claims['nbf'] ?? null;
        $tokenAudience = $claims['aud'] ?? null;
        $audiences = is_string($tokenAudience) ? [$tokenAudience] : $tokenAudience;
        if (
            ($claims['iss'] ?? null) !== $issuer
            || !is_array($audiences)
            || !in_array($audience, $audiences, true)
            || !is_int($issuedAt)
            || !is_int($expiresAt)
            || $issuedAt > $now + 60
            || $expiresAt <= $now
            || $expiresAt <= $issuedAt
            || $expiresAt - $issuedAt > self::MAX_TOKEN_LIFETIME
            || ($notBefore !== null && (!is_int($notBefore) || $notBefore > $now + 60))
        ) {
            throw new InvalidArgumentException('The access token is expired or has invalid claims.');
        }

        $employeeCode = $claims['employee_code'] ?? null;
        if (!is_string($employeeCode) || trim($employeeCode) === '' || strlen($employeeCode) > 80) {
            throw new InvalidArgumentException('The access token has no valid employee identity.');
        }

        return trim($employeeCode);
    }

    private function decodeJson(string $segment): array
    {
        $decoded = $this->decodeSegment($segment);
        try {
            $value = json_decode($decoded, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('The access token is malformed.');
        }

        if (!is_array($value)) {
            throw new InvalidArgumentException('The access token is malformed.');
        }

        return $value;
    }

    private function decodeSegment(string $segment): string
    {
        if ($segment === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $segment)) {
            throw new InvalidArgumentException('The access token is malformed.');
        }

        $padding = (4 - (strlen($segment) % 4)) % 4;
        $decoded = base64_decode(strtr($segment . str_repeat('=', $padding), '-_', '+/'), true);
        if (!is_string($decoded)) {
            throw new InvalidArgumentException('The access token is malformed.');
        }

        return $decoded;
    }
}
