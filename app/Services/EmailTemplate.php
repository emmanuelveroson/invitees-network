<?php
declare(strict_types=1);

namespace DiMaria\Services;

/** Branded HTML email layouts for INVITEES NETWORK. */
final class EmailTemplate
{
    public static function appUrl(string $path = ''): string
    {
        $base = rtrim((string) env('APP_URL', 'https://inviteescard.com/wifi'), '/');
        $path = ltrim($path, '/');
        return $path === '' ? $base : $base . '/' . $path;
    }

    public static function brandName(): string
    {
        return (string) env('APP_NAME', 'INVITEES NETWORK');
    }

    /**
     * @param array{
     *   preheader?:string,
     *   eyebrow?:string,
     *   title:string,
     *   intro?:string,
     *   code?:string,
     *   code_label?:string,
     *   details?:list<array{label:string,value:string}>,
     *   body_html?:string,
     *   cta_label?:string,
     *   cta_url?:string,
     *   footnote?:string
     * } $data
     */
    public static function render(array $data): string
    {
        $brand = self::brandName();
        $home = self::appUrl();
        $login = self::appUrl('pages/auth/login.html');
        $year = date('Y');
        $preheader = htmlspecialchars((string) ($data['preheader'] ?? $data['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $eyebrow = htmlspecialchars((string) ($data['eyebrow'] ?? $brand), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars((string) ($data['title'] ?? ''), ENT_QUOTES, 'UTF-8');
        $intro = htmlspecialchars((string) ($data['intro'] ?? ''), ENT_QUOTES, 'UTF-8');
        $footnote = htmlspecialchars(
            (string) ($data['footnote'] ?? 'If you did not request this, you can ignore this email.'),
            ENT_QUOTES,
            'UTF-8'
        );
        $code = isset($data['code']) ? preg_replace('/\D+/', '', (string) $data['code']) : '';
        $codeLabel = htmlspecialchars((string) ($data['code_label'] ?? 'Your verification code'), ENT_QUOTES, 'UTF-8');
        $bodyHtml = (string) ($data['body_html'] ?? '');
        $ctaLabel = htmlspecialchars((string) ($data['cta_label'] ?? ''), ENT_QUOTES, 'UTF-8');
        $ctaUrl = htmlspecialchars((string) ($data['cta_url'] ?? $login), ENT_QUOTES, 'UTF-8');

        $detailsHtml = '';
        $details = $data['details'] ?? [];
        if (is_array($details) && $details !== []) {
            $rows = '';
            foreach ($details as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $label = htmlspecialchars((string) ($row['label'] ?? ''), ENT_QUOTES, 'UTF-8');
                $value = htmlspecialchars((string) ($row['value'] ?? ''), ENT_QUOTES, 'UTF-8');
                if ($label === '' && $value === '') {
                    continue;
                }
                $rows .= '<tr>'
                    . '<td style="padding:10px 0;border-bottom:1px solid #E2E8F0;color:#64748B;font-size:13px;width:38%;">' . $label . '</td>'
                    . '<td style="padding:10px 0;border-bottom:1px solid #E2E8F0;color:#0F172A;font-size:13px;font-weight:700;text-align:right;">' . $value . '</td>'
                    . '</tr>';
            }
            if ($rows !== '') {
                $detailsHtml = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:22px 0 8px;border-collapse:collapse;">'
                    . $rows . '</table>';
            }
        }

        $codeHtml = '';
        if ($code !== '') {
            // Single-line OTP: no spaces between digits (spaces wrap in Gmail/iOS).
            // Moderate tracking + table cell keeps all 6 digits on one row on phones.
            $codeHtml = '<div style="margin:26px 0 8px;text-align:center;">'
                . '<div style="color:#64748B;font-size:12px;font-weight:700;letter-spacing:.12em;text-transform:uppercase;margin-bottom:10px;">'
                . $codeLabel . '</div>'
                . '<table role="presentation" cellpadding="0" cellspacing="0" align="center" style="margin:0 auto;border-collapse:separate;">'
                . '<tr><td align="center" style="padding:14px 18px;border-radius:16px;background:#0F172A;'
                . 'background-image:linear-gradient(135deg,#0F172A,#1E3A8A);">'
                . '<span style="display:inline-block;color:#FFFFFF;font-size:26px;font-weight:800;'
                . 'letter-spacing:0.14em;font-family:Consolas,Monaco,\'Courier New\',monospace;'
                . 'white-space:nowrap;word-break:keep-all;mso-line-height-rule:exactly;line-height:1.15;'
                . 'padding-right:0.14em;">'
                . htmlspecialchars($code, ENT_QUOTES, 'UTF-8')
                . '</span></td></tr></table></div>';
        }

        $ctaHtml = '';
        if ($ctaLabel !== '') {
            $ctaHtml = '<div style="margin:28px 0 8px;text-align:center;">'
                . '<a href="' . $ctaUrl . '" style="display:inline-block;padding:14px 28px;border-radius:12px;'
                . 'background:linear-gradient(135deg,#F57200,#E06500);color:#fff;font-size:14px;font-weight:800;'
                . 'text-decoration:none;box-shadow:0 12px 28px rgba(245,114,0,.28);">' . $ctaLabel . '</a></div>';
        }

        $introHtml = $intro !== ''
            ? '<p style="margin:0 0 12px;color:#475569;font-size:15px;line-height:1.65;">' . $intro . '</p>'
            : '';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1.0">'
            . '<title>' . $title . '</title></head>'
            . '<body style="margin:0;padding:0;background:#0B1220;font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $preheader . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#0B1220;padding:28px 12px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:620px;border-collapse:separate;">'
            . '<tr><td style="padding:0 0 16px;text-align:center;">'
            . '<a href="' . htmlspecialchars($home, ENT_QUOTES, 'UTF-8') . '" style="text-decoration:none;display:inline-flex;align-items:center;gap:10px;">'
            . '<span style="display:inline-block;width:36px;height:36px;border-radius:11px;background:linear-gradient(135deg,#F57200,#E06500);'
            . 'color:#fff;font-weight:800;font-size:14px;line-height:36px;text-align:center;">IN</span>'
            . '<span style="color:#F8FAFC;font-size:16px;font-weight:800;letter-spacing:-.02em;">' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') . '</span>'
            . '</a></td></tr>'
            . '<tr><td style="background:#FFFFFF;border-radius:22px;overflow:hidden;box-shadow:0 24px 60px rgba(0,0,0,.35);">'
            . '<div style="height:6px;background:linear-gradient(90deg,#F57200,#1E3A8A,#38BDF8);"></div>'
            . '<div style="padding:32px 28px 28px;">'
            . '<div style="color:#F57200;font-size:11px;font-weight:800;letter-spacing:.14em;text-transform:uppercase;margin-bottom:10px;">'
            . $eyebrow . '</div>'
            . '<h1 style="margin:0 0 14px;color:#0F172A;font-size:26px;line-height:1.2;letter-spacing:-.03em;">' . $title . '</h1>'
            . $introHtml
            . $codeHtml
            . $detailsHtml
            . $bodyHtml
            . $ctaHtml
            . '<p style="margin:24px 0 0;color:#94A3B8;font-size:12px;line-height:1.55;">' . $footnote . '</p>'
            . '</div></td></tr>'
            . '<tr><td style="padding:18px 8px 0;text-align:center;color:#64748B;font-size:12px;line-height:1.6;">'
            . '<a href="' . htmlspecialchars($home, ENT_QUOTES, 'UTF-8') . '" style="color:#93C5FD;text-decoration:none;font-weight:700;">' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') . '</a>'
            . ' · Wi-Fi billing, wallets &amp; alerts<br>'
            . '© ' . $year . ' ' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8')
            . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    public static function otp(string $purpose, string $code, int $minutes = 10, ?string $phoneHint = null, ?string $emailHint = null): array
    {
        $purpose = strtolower($purpose);
        $map = [
            'login' => ['Login OTP', 'Use this code to finish signing in to your INVITEES NETWORK account.'],
            'signup' => ['Signup OTP', 'Enter this code to verify your phone and activate your business account.'],
            'reset' => ['Password reset OTP', 'Enter this code to continue resetting your password securely.'],
        ];
        [$title, $intro] = $map[$purpose] ?? ['Verification OTP', 'Use this INVITEES NETWORK verification code to continue.'];
        $details = [
            ['label' => 'Valid for', 'value' => $minutes . ' minutes'],
            ['label' => 'Channel', 'value' => 'SMS + Email'],
        ];
        if ($phoneHint) {
            $details[] = ['label' => 'Phone', 'value' => $phoneHint];
        }
        if ($emailHint) {
            $details[] = ['label' => 'Email', 'value' => $emailHint];
        }
        $html = self::render([
            // Gmail shows preheader; keep code visible for quick find
            'preheader' => "Your OTP is {$code}. Valid {$minutes} minutes.",
            'eyebrow' => 'Secure access',
            'title' => $title,
            'intro' => $intro,
            'code' => $code,
            'code_label' => 'One-time passcode',
            'details' => $details,
            'cta_label' => 'Open sign-in',
            'cta_url' => self::appUrl('pages/auth/login.html'),
            'footnote' => 'Never share this code. INVITEES NETWORK staff will never ask for it.',
        ]);
        $text = self::brandName() . " {$title}\n\nYour OTP code is: {$code}\nValid for {$minutes} minutes.\n"
            . "If you did not request this, ignore this email.\n"
            . self::appUrl('pages/auth/login.html');
        // Subject includes OTP keyword so Gmail search / filters catch it (not Promotions-looking).
        return [
            'subject' => self::brandName() . " OTP {$code}",
            'html' => $html,
            'text' => $text,
        ];
    }

    public static function alert(string $title, string $body, array $details = [], ?string $ctaLabel = null, ?string $ctaUrl = null): array
    {
        $html = self::render([
            'preheader' => $title . ' — ' . $body,
            'eyebrow' => 'Account alert',
            'title' => $title,
            'intro' => $body,
            'details' => $details,
            'cta_label' => $ctaLabel ?? 'Open dashboard',
            'cta_url' => $ctaUrl ?? self::appUrl('pages/auth/login.html'),
        ]);
        return [
            'subject' => self::brandName() . ' · ' . $title,
            'html' => $html,
            'text' => $title . "\n\n" . $body . "\n" . ($ctaUrl ?? self::appUrl()),
        ];
    }
}
