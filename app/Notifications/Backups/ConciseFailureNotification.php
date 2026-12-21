<?php

namespace App\Notifications\Backups;

use Exception;
use Illuminate\Notifications\Messages\MailMessage;
use Spatie\Backup\Notifications\BaseNotification;

/**
 * Shared shape for the backup failure mails: what failed, the error
 * message, and where the full trace lives — never the trace itself
 * (spatie's default mail pastes getTraceAsString() into the body, and
 * a 40-frame stack buries the one actionable line). The trace must
 * already be durably recorded elsewhere by the time this renders;
 * the concrete classes guarantee that.
 */
abstract class ConciseFailureNotification extends BaseNotification
{
    protected function conciseFailureMail(string $subject, string $body, Exception $exception): MailMessage
    {
        // An exception with no message would render an empty error
        // line; the class name is the fallback the admin can act on.
        $error = trim((string) $exception->getMessage()) !== '' ? $exception->getMessage() : $exception::class;

        $mail = (new MailMessage)
            ->error()
            ->from($this->config()->notifications->mail->from->address, $this->config()->notifications->mail->from->name)
            ->subject($subject)
            ->line($body)
            ->line(__('backups.mail_error_line', ['error' => $error]))
            ->line(__('backups.mail_trace_in_log'));

        $this->backupDestinationProperties()->each(fn ($value, $name) => $mail->line("{$name}: {$value}"));

        return $mail;
    }
}
