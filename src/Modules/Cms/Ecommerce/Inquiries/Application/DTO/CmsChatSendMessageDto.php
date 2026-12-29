<?php

declare(strict_types=1);

/** @license For full copyright and license information, please see the LICENSE.md file. */

namespace App\Modules\Cms\Ecommerce\Inquiries\Application\DTO;

defined('AMMONLY_APP') || exit('Direct script access is forbidden.');

use Yiisoft\Validator\Rule\Length;
use Yiisoft\Validator\Rule\Required;

/**
 * Validated DTO for appending a customer message to a product inquiry thread.
 *
 * @package App\Modules\Cms\Ecommerce\Inquiries\Application\DTO
 */
final class CmsChatSendMessageDto
{
    #[Required(message: 'Missing conversation thread token.')]
    #[Length(min: 16, max: 128)]
    public string $threadToken = '';

    #[Required(message: 'Message content cannot be empty.')]
    #[Length(min: 2, max: 4000)]
    public string $message = '';

    public function __construct(
        string $threadToken = '',
        string $message = ''
    ) {
        $this->threadToken = trim($threadToken);
        $this->message = trim($message);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'thread_token', 'threadToken' => $this->threadToken,
            'message'                     => $this->message,
            default                       => null,
        };
    }

    public function __set(string $name, mixed $value): void
    {
        match ($name) {
            'thread_token', 'threadToken' => $this->threadToken = trim((string) $value),
            'message'                     => $this->message = trim((string) $value),
            default                       => null,
        };
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['thread_token', 'threadToken', 'message'], true);
    }
}
