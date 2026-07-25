<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Branch;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\Branch\Command\ActivateBranch;
use AutoWashManager\Application\Branch\Command\DeactivateBranch;
use AutoWashManager\Application\Branch\Exception\BranchValidationException;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * Handles branch form submissions.
 *
 * WHAT A CONTROLLER DOES HERE, exhaustively: check the capability, check the
 * nonce, unslash and sanitise the raw request, hand the result to
 * BranchFormInput, call one Application service method, record a notice, and
 * redirect. It makes no decision about what is allowed — every such decision
 * belongs to the aggregate or to BranchService, and this class only reports
 * their answers.
 *
 * That is why the catch blocks are the longest part of it. A controller that
 * decided, for example, that the default branch cannot be deactivated would be
 * a second copy of a rule the aggregate already owns, and the two would
 * eventually disagree. Instead the rule is invoked and its refusal is displayed.
 *
 * SUBMISSIONS ARRIVE AT admin-post.php, not at the screen. Handling a POST on
 * the page that renders it means the handler runs after WordPress has begun
 * output, so a redirect is no longer possible and Post/Redirect/Get is lost.
 * Routing through admin_post_* keeps the write and the render in separate
 * requests.
 *
 * SANITISATION HAPPENS HERE AND VALIDATION DOES NOT. Unslashing and
 * sanitize_text_field are WordPress concerns and live at the WordPress boundary;
 * deciding whether a string is a usable timezone belongs to BranchFormInput,
 * which is testable precisely because it never calls a WordPress function.
 */
final class BranchController implements SubscriberInterface
{
    public const ACTION_SAVE   = 'awm_save_branch';
    public const ACTION_STATUS = 'awm_branch_status';

    public function __construct(
        private readonly BranchService $branches,
        private readonly FlashNotices $notices,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_post_' . self::ACTION_SAVE   => 'save',
            'admin_post_' . self::ACTION_STATUS => 'changeStatus',
        ];
    }

    /**
     * Creates a branch, or updates an existing one.
     */
    public function save(): void
    {
        $this->authorise(self::ACTION_SAVE);

        $input    = $this->sanitisedPost();
        $branchId = $this->postedBranchId();

        $form = null === $branchId
            ? BranchFormInput::forCreate($input)
            : BranchFormInput::forUpdate($branchId, $input);

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($branchId);
        }

        try {
            if (null === $branchId) {
                $created = $this->branches->create($form->createCommand());

                $this->notices->success(__('Branch created.', 'autowash-manager'));
                $this->redirectToForm($created);
            }

            $this->branches->updateDetails($form->updateCommand());

            $this->notices->success(__('Branch updated.', 'autowash-manager'));
        } catch (BranchValidationException | InvalidValueException $e) {
            // The rule lives in the Domain or in BranchService. This reports it.
            $this->notices->error($e->getMessage());
        } catch (BranchNotFoundException) {
            $this->notices->error(__('That branch no longer exists.', 'autowash-manager'));
            $this->redirectToList();
        }

        $this->redirectToForm($branchId);
    }

    /**
     * Activates or deactivates a branch.
     *
     * There is no delete, and none is offered: a branch is the parent of every
     * customer, vehicle and booking, so removing it would strand them (ADR-018).
     * Deactivation is the removal, and the aggregate refuses it for the default
     * branch.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $branchId = $this->postedBranchId();

        if (null === $branchId) {
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList();
        }

        $activating = 'activate' === $this->sanitisedPost()['status_action'];

        try {
            if ($activating) {
                $this->branches->activate(new ActivateBranch($branchId));

                $this->notices->success(__('Branch activated.', 'autowash-manager'));
            } else {
                $this->branches->deactivate(new DeactivateBranch($branchId));

                $this->notices->success(__('Branch deactivated.', 'autowash-manager'));
            }
        } catch (InvalidValueException $e) {
            // The default branch cannot be deactivated. The aggregate decides
            // that; this only says so.
            $this->notices->error($e->getMessage());
        } catch (BranchNotFoundException) {
            $this->notices->error(__('That branch no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList();
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    /**
     * Refuses the request unless the user may act and the request came from us.
     *
     * Both checks, always, in this order. The capability answers "may this
     * person do it"; the nonce answers "did this person mean to" — a nonce alone
     * would let a low-privileged user act, and a capability alone would let any
     * page on the internet act on an administrator's behalf.
     */
    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_BRANCHES)) {
            wp_die(
                esc_html__('You do not have permission to manage branches.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        check_admin_referer($action);
    }

    /**
     * The posted request, unslashed and sanitised.
     *
     * WordPress adds slashes to every superglobal, so unslashing precedes
     * sanitising — reversed, a legitimate apostrophe survives as an escaped one
     * and is stored that way.
     *
     * @return array<string, string>
     */
    private function sanitisedPost(): array
    {
        $fields = [
            'name', 'timezone', 'currency', 'phone', 'email',
            'address_line_1', 'address_line_2', 'city', 'country_code',
            'status_action',
        ];

        $clean = [];

        foreach ($fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
                $clean[$field] = '';

                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            $clean[$field] = sanitize_text_field(wp_unslash($_POST[$field]));
        }

        return $clean;
    }

    /**
     * The branch being acted on, or null when creating.
     *
     * An identifier that is present but unusable is treated as absent rather
     * than trusted: BranchId refuses anything below 1, so a tampered value
     * cannot become a lookup.
     */
    private function postedBranchId(): ?BranchId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() has already run check_admin_referer().
        $raw = isset($_POST['branch_id']) ? (int) $_POST['branch_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return BranchId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function redirectToList(): never
    {
        wp_safe_redirect(admin_url('admin.php?page=' . BranchScreen::SLUG));

        exit;
    }

    private function redirectToForm(?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=edit');

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        } else {
            $url = admin_url('admin.php?page=' . BranchScreen::SLUG . '&action=new');
        }

        wp_safe_redirect($url);

        exit;
    }
}
