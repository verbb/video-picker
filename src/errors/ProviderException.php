<?php
namespace verbb\videopicker\errors;

use Exception;
use Throwable;

/**
 * A provider refused or failed a request. The message is unchanged for logs and existing callers, and `reason` holds
 * only the provider's explanation, without server details such as file paths, so the CP can show it outside devMode.
 */
class ProviderException extends Exception
{
    // Properties
    // =========================================================================

    public ?string $reason = null;


    // Public Methods
    // =========================================================================

    public function __construct(string $message, ?string $reason = null, ?Throwable $previous = null)
    {
        $this->reason = $reason;

        parent::__construct($message, 0, $previous);
    }

    public function getReason(): string
    {
        return $this->reason ?? $this->getMessage();
    }
}
