<?php

declare(strict_types=1);

namespace ProcessWire;

use SimpleWire\Queue\Queue;

if (!function_exists('ProcessWire\simplequeue')) {
    /**
     * Return the Queue singleton instance.
     *
    * @return Queue
     */
    function simplequeue(): Queue
    {
        return wire()->simplequeue;
    }
}

if (!function_exists('ProcessWire\queue')) {
    /**
     * Return the Queue singleton instance.
     *
     * Usage:
     *   queue()->push('SendEmailJob', ['to' => 'user@example.com', ...])
     *   queue()->process()
     *   queue()->stats()
     *
    * @return Queue
     */
    function queue(): Queue
    {
        return wire()->simplequeue;
    }
}
