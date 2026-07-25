<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Customer;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Customer\Command\ActivateCustomer;
use AutoWashManager\Application\Customer\Command\ChangeCustomerPhone;
use AutoWashManager\Application\Customer\Command\DeactivateCustomer;
use AutoWashManager\Application\Customer\Command\SetMarketingConsent;
use AutoWashManager\Application\Customer\CustomerService;
use AutoWashManager\Application\Customer\Exception\CustomerValidationException;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\Customer\CustomerId;
use AutoWashManager\Domain\Customer\Exception\CustomerNotFoundException;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * Handles customer form submissions.
 *
 * The shape every controller in this plugin uses: capability, nonce, sanitise,
 * build command, call an Application service, flash, redirect. It makes no
 * decision about what is allowed — that a customer cannot be registered at an
 * inactive branch, and that two customers at one branch may not share a phone
 * number, are CustomerService's rules, and this class reports their answers.
 *
 * TWO ACTIONS, NOT THREE. There is no reorder: customers have no display order,
 * because a customer list is read by searching, not by arranging.
 *
 * AN EDIT ISSUES UP TO THREE COMMANDS, like the catalogue. The Application layer
 * deliberately splits details, phone and consent, and those commands are reused
 * rather than merged. Each is a no-op when nothing changed, so a submission that
 * touches only the notes writes once.
 *
 * IT NEVER CATCHES CustomerPersistenceException. That class is the repository's,
 * and its writeFailed() message carries the raw database error for support — text
 * that must not reach a browser. A duplicate number an operator can actually fix
 * arrives as CustomerValidationException instead, thrown by the service before
 * any write. An integrity failure that gets past that check is an operational
 * fault, and it is left to surface as one rather than being dressed up as a form
 * error.
 */
final class CustomerController implements SubscriberInterface
{
    public const ACTION_SAVE   = 'awm_save_customer';
    public const ACTION_STATUS = 'awm_customer_status';

    public function __construct(
        private readonly CustomerService $customers,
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

    public function save(): void
    {
        $this->authorise(self::ACTION_SAVE);

        $input      = $this->sanitisedPost();
        $customerId = $this->postedCustomerId();
        $branchId   = $this->postedBranchId();

        if (null === $customerId && null === $branchId) {
            // A registration needs a branch to register at. An edit does not:
            // the customer id already determines the branch, and the aggregate
            // cannot move.
            $this->notices->error(__('No branch was specified.', 'autowash-manager'));
            $this->redirectToList(null);
        }

        $form = null === $customerId
            ? CustomerFormInput::forCreate($branchId, $input)
            : CustomerFormInput::forUpdate($customerId, $input);

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($customerId, $branchId);
        }

        try {
            if (null === $customerId) {
                $created = $this->customers->create($form->createCommand());

                $this->notices->success(__('Customer added.', 'autowash-manager'));
                $this->redirectToForm($created, $branchId);
            }

            // The phone goes first: it is the one field that can be refused, and
            // refusing it before the rest is written keeps a rejected edit from
            // half-applying.
            $this->customers->changePhone(new ChangeCustomerPhone($customerId, $form->phone()));
            $this->customers->updateDetails($form->updateCommand());
            $this->customers->setMarketingConsent(
                new SetMarketingConsent($customerId, $form->marketingConsent())
            );

            $this->notices->success(__('Customer updated.', 'autowash-manager'));
        } catch (CustomerValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (CustomerNotFoundException | BranchNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($customerId, $branchId);
    }

    /**
     * Takes a customer off the branch's active list, or brings them back.
     *
     * THIS IS NOT DELETION, and the labels say so. A customer accumulates
     * vehicles, bookings and payment history; removing the record would orphan
     * all of it (ADR-018). Erasing the personal data of someone exercising a
     * right to be forgotten is a separate anonymisation flow that preserves
     * financial records, and it is deliberately not reachable from this screen.
     *
     * Reinstatement is never refused: an inactive customer keeps their number,
     * so nothing can have taken it while they were away.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $customerId = $this->postedCustomerId();
        $branchId   = $this->postedBranchId();

        if (null === $customerId) {
            $this->notices->error(__('No customer was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        try {
            if ('activate' === $this->sanitisedPost()['status_action']) {
                $this->customers->activate(new ActivateCustomer($customerId));

                $this->notices->success(__('Customer reinstated.', 'autowash-manager'));
            } else {
                $this->customers->deactivate(new DeactivateCustomer($customerId));

                $this->notices->success(__('Customer deactivated.', 'autowash-manager'));
            }
        } catch (CustomerValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (CustomerNotFoundException) {
            $this->notices->error(__('That customer no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_CUSTOMERS)) {
            wp_die(
                esc_html__('You do not have permission to manage customers.', 'autowash-manager'),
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
        $fields = [
            'type',
            'first_name',
            'last_name',
            'company_name',
            'phone',
            'email',
            'notes',
            'preferred_language',
            'marketing_consent',
            'status_action',
        ];

        $clean = [];

        foreach ($fields as $field) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
            if (!isset($_POST[$field]) || !is_string($_POST[$field])) {
                $clean[$field] = '';

                continue;
            }

            // Notes are the one multi-line field, and sanitize_text_field()
            // would flatten the line breaks an operator typed deliberately.
            $clean[$field] = 'notes' === $field
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                ? sanitize_textarea_field(wp_unslash($_POST[$field]))
                // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
                : sanitize_text_field(wp_unslash($_POST[$field]));
        }

        return $clean;
    }

    private function postedCustomerId(): ?CustomerId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['customer_id']) ? (int) $_POST['customer_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return CustomerId::fromInt($raw);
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
        $url = admin_url('admin.php?page=' . CustomerScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?CustomerId $customerId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . CustomerScreen::SLUG);

        $url .= null === $customerId
            ? '&action=new'
            : '&action=edit&customer=' . $customerId->toInt();

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
