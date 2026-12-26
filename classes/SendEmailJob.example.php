<?php

namespace ProcessWire;

/**
 * Example Job: SendEmailJob
 *
 * Demonstrates the basic structure of a SimpleWire Queue job handler.
 *
 * To use:
 * 1. Copy this file to /site/jobs/SendEmailJob.php
 * 2. Push a job: queue()->push('SendEmailJob', $data)
 *
 * All job handlers must be placed in /site/jobs/ and define a handle() method.
 */
class SendEmailJob
{
    /**
     * Handle the job.
     *
     * Called when the job is processed. Throw an exception to trigger retry logic.
     *
     * @param array{to?: string|array<array-key, string>, subject?: string, body?: string, from?: string, attachments?: list<string>} $data
     * @throws \Exception
     */
    public function handle(array $data): void
    {
        if (empty($data['to']) || empty($data['subject'])) {
            throw new \Exception('Missing required email fields');
        }

        $mail = wire()->mail->new();
        $mail->to($data['to']);
        $mail->subject($data['subject']);
        $mail->body($data['body'] ?? '');

        if (!empty($data['from'])) {
            $mail->from($data['from']);
        }

        if (!empty($data['attachments'])) {
            foreach ($data['attachments'] as $attachment) {
                $mail->attachment($attachment);
            }
        }

        if (!$mail->send()) {
            throw new \Exception('Failed to send email');
        }

        wire('log')->save('emails', 'Email sent.');
    }
}

/*
Usage Examples:

// Basic email
queue()->push('SendEmailJob', [
    'to'      => 'user@example.com',
    'subject' => 'Welcome!',
    'body'    => 'Thanks for joining our site.',
]);

// With priority and delay
queue()->push('SendEmailJob', [
    'to'      => 'user@example.com',
    'subject' => 'Monthly Newsletter',
    'body'    => 'Here is your monthly update...',
    'from'    => 'newsletter@example.com',
], [
    'priority' => 'normal',
    'delay'    => 300, // Send in 5 minutes
]);

// Scheduled for a specific time
queue()->push('SendEmailJob', [
    'to'      => 'user@example.com',
    'subject' => 'Reminder',
    'body'    => "Don't forget about tomorrow's meeting!",
], [
    'at' => '2026-01-07 09:00:00',
]);

// High priority with more retries
queue()->push('SendEmailJob', [
    'to'      => 'admin@example.com',
    'subject' => 'Critical Alert',
    'body'    => 'System requires attention!',
], [
    'priority'     => 'high',
    'max_attempts' => 5,
]);
*/
