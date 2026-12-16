<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit code someone asked for on "Forgot password?" (AuthController::sendResetCode). */
class PasswordResetCode extends Mailable
{
    public function __construct(public string $name, public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: "{$this->code} is your password reset code");
    }

    public function content(): Content
    {
        $name = e($this->name);
        $code = e($this->code);
        $app = e(config('mail.from.name') ?: config('app.name'));

        return new Content(htmlString: <<<HTML
            <div style="font-family:Arial,Helvetica,sans-serif;max-width:480px;margin:0 auto;padding:24px;color:#0f1c2e">
              <p>Hello {$name},</p>
              <p>Use this code to choose a new password for your {$app} account:</p>
              <p style="margin:24px 0;font-size:32px;font-weight:bold;letter-spacing:8px;color:#0b7f62">{$code}</p>
              <p>The code works for {$this->minutes} minutes. If you didn’t ask to reset your password, you can ignore this email: your password stays the same.</p>
              <p style="color:#5f7286" lang="km">លេខកូដនេះប្រើបាន {$this->minutes} នាទី។ បើអ្នកមិនបានស្នើប្ដូរពាក្យសម្ងាត់ទេ សូមកុំខ្វល់។</p>
            </div>
            HTML);
    }
}
