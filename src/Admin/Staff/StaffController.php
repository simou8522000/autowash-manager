<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Staff;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Staff\Command\ActivateStaff;
use AutoWashManager\Application\Staff\Command\DeactivateStaff;
use AutoWashManager\Application\Staff\Command\ReorderStaff;
use AutoWashManager\Application\Staff\Exception\StaffValidationException;
use AutoWashManager\Application\Staff\StaffService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;
use AutoWashManager\Domain\Staff\Exception\StaffNotFoundException;
use AutoWashManager\Domain\Staff\StaffId;

/**
 * Handles roster form submissions.
 *
 * The Branch and Service controllers' shape, unchanged: capability, nonce,
 * sanitise, build command, call an Application service, flash, redirect. It makes
 * no decision about what is allowed — that a roster cannot be added to an
 * inactive branch, and that a reorder may not reach another branch's roster, are
 * StaffService's rules, and this class reports their answers.
 *
 * ONE COLLABORATOR, NOT TWO. ServiceController also holds BranchService because a
 * price needs the branch's currency; nothing on a staff record is denominated in
 * anything, so the branch id travels as a hidden field and is never dereferenced
 * here.
 *
 * AN EDIT ISSUES ONE COMMAND. UpdateStaffDetails already carries both editable
 * fields, so unlike the catalogue there is no three-command sequence.
 */
final class StaffController implements SubscriberInterface
{
    public const ACTION_SAVE    = 'awm_save_staff';
    public const ACTION_STATUS  = 'awm_staff_status';
    public const ACTION_REORDER = 'awm_reorder_staff';

    public function __construct(
        private readonly StaffService $staff,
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

        $input    = $this->sanitisedPost();
        $staffId  = $this->postedStaffId();
        $branchId = $this->postedBranchId();

        if (null === $staffId && null === $branchId) {
            // A create needs a roster to add to. An edit does not: the staff id
            // already determines the branch, and the aggregate cannot move.
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList(null);
        }

        $form = null === $staffId
            ? StaffFormInput::forCreate($branchId, $input)
            : StaffFormInput::forUpdate($staffId, $input);

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($staffId, $branchId);
        }

        try {
            if (null === $staffId) {
                $created = $this->staff->create($form->createCommand());

                $this->notices->success(__('Staff member added.', 'autowash-manager'));
                $this->redirectToForm($created, $branchId);
            }

            $this->staff->updateDetails($form->updateCommand());

            $this->notices->success(__('Staff member updated.', 'autowash-manager'));
        } catch (StaffValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (StaffNotFoundException | BranchNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($staffId, $branchId);
    }

    /**
     * Takes someone off the roster, or brings them back.
     *
     * There is no delete (ADR-018): a staff record accumulates history, and
     * removing it would strand whatever comes to reference it. Deactivation is
     * the removal, and — unlike a service — a return is never refused, because
     * staff names carry no uniqueness rule that could have been taken meanwhile.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $staffId  = $this->postedStaffId();
        $branchId = $this->postedBranchId();

        if (null === $staffId) {
            $this->notices->error(__('No staff member was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        try {
            if ('activate' === $this->sanitisedPost()['status_action']) {
                $this->staff->activate(new ActivateStaff($staffId));

                $this->notices->success(__('Staff member reinstated.', 'autowash-manager'));
            } else {
                $this->staff->deactivate(new DeactivateStaff($staffId));

                $this->notices->success(__('Staff member removed from the roster.', 'autowash-manager'));
            }
        } catch (StaffValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (StaffNotFoundException) {
            $this->notices->error(__('That staff member no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    /**
     * Applies a new display order to a branch's roster.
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
            $this->staff->reorder(
                new ReorderStaff($branchId, StaffFormInput::orderedIdsFrom($positions))
            );

            $this->notices->success(__('Order saved.', 'autowash-manager'));
        } catch (StaffValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (StaffNotFoundException) {
            $this->notices->error(__('One of those staff members no longer exists.', 'autowash-manager'));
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
                esc_html__('You do not have permission to manage staff.', 'autowash-manager'),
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
        $fields = ['full_name', 'phone', 'status_action'];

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

    private function postedStaffId(): ?StaffId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['staff_id']) ? (int) $_POST['staff_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return StaffId::fromInt($raw);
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
        $url = admin_url('admin.php?page=' . StaffScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?StaffId $staffId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . StaffScreen::SLUG);

        $url .= null === $staffId
            ? '&action=new'
            : '&action=edit&staff=' . $staffId->toInt();

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
