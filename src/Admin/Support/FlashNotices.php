<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Support;

/**
 * Carries a message across the redirect that follows a form submission.
 *
 * WHY A REDIRECT AT ALL. Rendering a page directly from a POST leaves the
 * browser holding a resubmittable request: the operator refreshes, the browser
 * offers to send the form again, and a second branch is created. Post/Redirect/
 * Get is the standard cure and the reason a message has to survive a request.
 *
 * WHY NOT THE QUERY STRING. A message in the URL is attacker-controlled input
 * rendered in the admin area — the classic reflected-XSS shape — and it survives
 * bookmarking and sharing, so an operator can be shown "Branch deleted" by
 * following a link. Storing the message server-side keeps the URL free of
 * anything that gets echoed.
 *
 * Keyed per user, and read once: two administrators working simultaneously must
 * not see each other's notices, and a notice must not reappear on the next page
 * load. Expiry is short because a message nobody saw within a minute is a
 * message about a page they have long since left.
 */
final class FlashNotices
{
    private const PREFIX = 'awm_notices_';
    private const TTL    = 60;

    public const SUCCESS = 'success';
    public const ERROR   = 'error';

    public function success(string $message): void
    {
        $this->add(self::SUCCESS, $message);
    }

    public function error(string $message): void
    {
        $this->add(self::ERROR, $message);
    }

    /**
     * @return list<array{type: string, message: string}>
     */
    public function pull(): array
    {
        $key    = $this->key();
        $stored = get_transient($key);

        delete_transient($key);

        if (!is_array($stored)) {
            return [];
        }

        $notices = [];

        foreach ($stored as $notice) {
            if (!is_array($notice) || !isset($notice['type'], $notice['message'])) {
                continue;
            }

            $notices[] = [
                'type'    => self::ERROR === $notice['type'] ? self::ERROR : self::SUCCESS,
                'message' => (string) $notice['message'],
            ];
        }

        return $notices;
    }

    private function add(string $type, string $message): void
    {
        $key      = $this->key();
        $existing = get_transient($key);
        $notices  = is_array($existing) ? $existing : [];

        $notices[] = ['type' => $type, 'message' => $message];

        set_transient($key, $notices, self::TTL);
    }

    private function key(): string
    {
        return self::PREFIX . get_current_user_id();
    }
}
