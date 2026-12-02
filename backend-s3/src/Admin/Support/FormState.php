<?php
declare(strict_types=1);

namespace S3Gateway\Admin\Support;

use S3Gateway\Admin\Security\SessionStore;

/**
 * One-shot field-level form state carried in the session across a redirect.
 *
 * Server-side validation failures are stored here so the next render can put
 * the message below the offending field and repopulate the submitted value,
 * matching the reactive validation the panel does in the browser.
 */
final readonly class FormState
{
    private const string KEY = 'admin_form_state';

    public function __construct(private SessionStore $session)
    {
    }

    /**
     * @param array<string,string> $errors
     * @param array<string,string> $old
     */
    public function store(array $errors, array $old = []): void
    {
        $this->session->set(self::KEY, ['errors' => $errors, 'old' => $old]);
    }

    /**
     * @return array{errors: array<string,string>, old: array<string,string>}
     */
    public function pull(): array
    {
        $state = $this->session->get(self::KEY);
        $this->session->remove(self::KEY);

        $errors = [];
        $old = [];

        if (is_array($state)) {
            if (isset($state['errors']) && is_array($state['errors'])) {
                foreach ($state['errors'] as $field => $message) {
                    if (is_string($field) && is_string($message)) {
                        $errors[$field] = $message;
                    }
                }
            }

            if (isset($state['old']) && is_array($state['old'])) {
                foreach ($state['old'] as $field => $value) {
                    if (is_string($field) && is_scalar($value)) {
                        $old[$field] = (string)$value;
                    }
                }
            }
        }

        return ['errors' => $errors, 'old' => $old];
    }
}
