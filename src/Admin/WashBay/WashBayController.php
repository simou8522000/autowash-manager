<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\WashBay;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\WashBay\Command\ActivateWashBay;
use AutoWashManager\Application\WashBay\Command\DeactivateWashBay;
use AutoWashManager\Application\WashBay\Command\ReorderWashBays;
use AutoWashManager\Application\WashBay\Exception\WashBayValidationException;
use AutoWashManager\Application\WashBay\WashBayService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\WashBay\Exception\WashBayNotFoundException;
use AutoWashManager\Domain\WashBay\WashBayId;

/**
 * Handles wash bay form submissions.
 *
 * The Branch, Service and Staff controllers' shape, unchanged: capability, nonce,
 * sanitise, build command, call an Application service, flash, redirect. It makes
 * no decision about what is allowed — that a bay cannot be added to an inactive
 * branch, that two active bays at a branch may not share a label, and that
 * returning a bay to service can therefore be refused, are all WashBayService's
 * rules, and this class reports their answers.
 *
 * THE REFUSAL ON REACTIVATION IS THE ONE THING THAT SETS THIS APART FROM STAFF.
 * A decommissioned bay keeps its label, so another bay may have taken it
 * meanwhile; bringing the old one back can fail for a reason the operator can act
 * on, and WashBayValidationException carries that message verbatim to the notice.
 *
 * ONE COLLABORATOR, like StaffController and unlike ServiceController: nothing on
 * a bay is denominated in a currency, so the branch id travels as a hidden field
 * and is never dereferenced here.
 */
final class WashBayController implements SubscriberInterface
{
    public const ACTION_SAVE    = 'awm_save_wash_bay';
    public const ACTION_STATUS  = 'awm_wash_bay_status';
    public const ACTION_REORDER = 'awm_reorder_wash_bays';

    public function __construct(
        private readonly WashBayService $washBays,
        private readonly FlashNotices $notices,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            'admin_post_' . self::ACTION_SAVE    => 'save',
            'admin_post_' . self::ACTION_STATUS  => 'changeStatus',
            'admin_post_' . self::ACTION_REORDER => 'reorder',
        ];
    }

    public function save(): void
    {
        $this->authorise(self::ACTION_SAVE);

        $input     = $this->sanitisedPost();
        $washBayId = $this->postedWashBayId();
        $branchId  = $this->postedBranchId();

        if (null === $washBayId && null === $branchId) {
            // A create needs a branch to add capacity to. An edit does not: the
            // bay id already determines the branch, and the aggregate cannot
            // move.
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList(null);
        }

        $form = null === $washBayId
            ? WashBayFormInput::forCreate($branchId, $input)
            : WashBayFormInput::forUpdate($washBayId, $input);

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($washBayId, $branchId);
        }

        try {
            if (null === $washBayId) {
                $created = $this->washBays->create($form->createCommand());

                $this->notices->success(__('Wash bay created.', 'autowash-manager'));
                $this->redirectToForm($created, $branchId);
            }

            $this->washBays->rename($form->renameCommand());

            $this->notices->success(__('Wash bay updated.', 'autowash-manager'));
        } catch (WashBayValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (WashBayNotFoundException | BranchNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($washBayId, $branchId);
    }

    /**
     * Takes a bay out of the branch's capacity, or returns it.
     *
     * There is no delete (ADR-018): a bay accrues history and will accrue booking
     * assignments once that module exists, so removing it would strand them.
     * Decommissioning is the removal — and unlike a staff member, a return can be
     * refused, because another bay may have taken the label while this one was
     * out of service. That refusal comes from the Application service, not from
     * here.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $washBayId = $this->postedWashBayId();
        $branchId  = $this->postedBranchId();

        if (null === $washBayId) {
            $this->notices->error(__('No wash bay was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        try {
            if ('activate' === $this->sanitisedPost()['status_action']) {
                $this->washBays->activate(new ActivateWashBay($washBayId));

                $this->notices->success(__('Wash bay returned to service.', 'autowash-manager'));
            } else {
                $this->washBays->deactivate(new DeactivateWashBay($washBayId));

                $this->notices->success(__('Wash bay taken out of service.', 'autowash-manager'));
            }
        } catch (WashBayValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (WashBayNotFoundException) {
            $this->notices->error(__('That wash bay no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    /**
     * Applies a new display order to a branch's bays.
     */
    public function reorder(): void
    {
        $this->authorise(self::ACTION_REORDER);

        $branchId = $this->postedBranchId();

        if (null === $branchId) {
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList(null);
        }

        // The one array-shaped field in this module. map_deep() is WordPress's
        // own idiom for unslashing and sanitising a submitted array in a single
        // expression, which is both shorter and easier to verify than a loop
        // that reads the superglobal element by element.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $submitted = isset($_POST['position']) && is_array($_POST['position'])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            ? map_deep(wp_unslash($_POST['position']), 'sanitize_text_field')
            : [];

        $positions = [];

        foreach ($submitted as $id => $position) {
            $positions[(int) $id] = is_scalar($position) ? (string) $position : '0';
        }

        try {
            $this->washBays->reorder(
                new ReorderWashBays($branchId, WashBayFormInput::orderedIdsFrom($positions))
            );

            $this->notices->success(__('Order saved.', 'autowash-manager'));
        } catch (WashBayValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (WashBayNotFoundException) {
            $this->notices->error(__('One of those wash bays no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_BRANCHES)) {
            wp_die(
                esc_html__('You do not have permission to manage wash bays.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        check_admin_referer($action);
    }

    /**
     * @return array<string, string>
     */
    private function sanitisedPost(): array
    {
        $fields = ['name', 'status_action'];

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

    private function postedWashBayId(): ?WashBayId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['wash_bay_id']) ? (int) $_POST['wash_bay_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return WashBayId::fromInt($raw);
        } catch (InvalidValueException) {
            return null;
        }
    }

    private function postedBranchId(): ?BranchId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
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

    private function redirectToList(?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . WashBayScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?WashBayId $washBayId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . WashBayScreen::SLUG);

        $url .= null === $washBayId
            ? '&action=new'
            : '&action=edit&wash_bay=' . $washBayId->toInt();

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
