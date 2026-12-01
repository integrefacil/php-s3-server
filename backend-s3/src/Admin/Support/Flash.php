<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

use S3Gateway\Admin\Security\SessionStore;

/**
 * One-shot messages carried in the session across a redirect.
 */
final readonly class Flash
{
    private const string KEY = 'admin_flash';

    public function __construct(private SessionStore $session)
    {
    }

    public function add(string $type, string $message): void
    {
        $messages = $this->session->get(self::KEY);
        if (!is_array($messages)) {
            $messages = [];
        }

        $messages[] = ['type' => $type, 'message' => $message];
        $this->session->set(self::KEY, $messages);
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public function pull(): array
    {
        $messages = $this->session->get(self::KEY);
        $this->session->remove(self::KEY);

        if (!is_array($messages)) {
            return [];
        }

        $result = [];
        foreach ($messages as $message) {
            if (is_array($message) && isset($message['type'], $message['message'])) {
                $result[] = [
                    'type' => (string)$message['type'],
                    'message' => (string)$message['message'],
                ];
            }
        }

        return $result;
    }
}
