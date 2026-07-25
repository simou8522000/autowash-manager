<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\ServiceCatalog;

use AutoWashManager\Admin\Support\FlashNotices;
use AutoWashManager\Application\Branch\BranchService;
use AutoWashManager\Application\ServiceCatalog\Command\ActivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServicePrice;
use AutoWashManager\Application\ServiceCatalog\Command\ChangeServiceVisibility;
use AutoWashManager\Application\ServiceCatalog\Command\DeactivateService;
use AutoWashManager\Application\ServiceCatalog\Command\ReorderServices;
use AutoWashManager\Application\ServiceCatalog\Exception\ServiceValidationException;
use AutoWashManager\Application\ServiceCatalog\ServiceCatalogService;
use AutoWashManager\Core\Hook\SubscriberInterface;
use AutoWashManager\Core\Security\Capabilities;
use AutoWashManager\Domain\Branch\BranchId;
use AutoWashManager\Domain\Branch\Exception\BranchNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\Exception\ServiceNotFoundException;
use AutoWashManager\Domain\ServiceCatalog\ServiceId;
use AutoWashManager\Domain\Shared\Currency;
use AutoWashManager\Domain\Shared\Exception\InvalidValueException;

/**
 * Handles catalogue form submissions.
 *
 * The Branch controller's shape, unchanged: capability, nonce, sanitise, build
 * command, call an Application service, flash, redirect. It makes no decision
 * about what is allowed — the duplicate-name rule, the branch-currency rule and
 * the "a retired service may keep its name" rule all live in
 * ServiceCatalogService and the aggregate, and this class reports their answers.
 *
 * TWO EXTRA COLLABORATORS, BOTH APPLICATION SERVICES. A service is priced in its
 * branch's currency, so building a Money requires knowing which currency is
 * authoritative. On create that comes from the branch, on edit from the service
 * itself. Reading it rather than trusting a posted field is not a business
 * decision — the Application layer would reject a mismatch anyway — it simply
 * avoids asking the browser for something the server already knows.
 *
 * AN EDIT ISSUES UP TO THREE COMMANDS. The Application layer deliberately splits
 * details, price and visibility, and those commands are reused rather than
 * merged into a new one. Each is a no-op when nothing changed.
 */
final class ServiceController implements SubscriberInterface
{
    public const ACTION_SAVE    = 'awm_save_service';
    public const ACTION_STATUS  = 'awm_service_status';
    public const ACTION_REORDER = 'awm_reorder_services';

    public function __construct(
        private readonly ServiceCatalogService $services,
        private readonly BranchService $branches,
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
        $serviceId = $this->postedServiceId();
        $branchId  = $this->postedBranchId();

        try {
            $form = null === $serviceId
                ? ServiceFormInput::forCreate(
                    $this->requireBranchId($branchId),
                    $this->branchCurrency($branchId),
                    $input
                )
                : ServiceFormInput::forUpdate($serviceId, $this->serviceCurrency($serviceId), $input);
        } catch (BranchNotFoundException | ServiceNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        if (!$form->isValid()) {
            foreach ($form->errors() as $message) {
                $this->notices->error($message);
            }

            $this->redirectToForm($serviceId, $branchId);
        }

        try {
            if (null === $serviceId) {
                $created = $this->services->create($form->createCommand());

                $this->notices->success(__('Service created.', 'autowash-manager'));
                $this->redirectToForm($created, $branchId);
            }

            $this->services->updateDetails($form->updateCommand());
            $this->services->changePrice(new ChangeServicePrice($serviceId, $form->price()));
            $this->services->changeVisibility(new ChangeServiceVisibility($serviceId, $form->isPublic()));

            $this->notices->success(__('Service updated.', 'autowash-manager'));
        } catch (ServiceValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (ServiceNotFoundException | BranchNotFoundException) {
            $this->notices->error(__('That record no longer exists.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        $this->redirectToForm($serviceId, $branchId);
    }

    /**
     * Retires a service, or returns it to the catalogue.
     *
     * There is no delete (ADR-018): a service accrues booking lines that
     * reference its id, and removing it would strand them. Retirement is
     * deactivation, and reactivation can be refused because another service may
     * have taken the name meanwhile — that refusal comes from the Application
     * service, not from here.
     */
    public function changeStatus(): void
    {
        $this->authorise(self::ACTION_STATUS);

        $serviceId = $this->postedServiceId();
        $branchId  = $this->postedBranchId();

        if (null === $serviceId) {
            $this->notices->error(__('No service was specified.', 'autowash-manager'));
            $this->redirectToList($branchId);
        }

        try {
            if ('activate' === $this->sanitisedPost()['status_action']) {
                $this->services->activate(new ActivateService($serviceId));

                $this->notices->success(__('Service activated.', 'autowash-manager'));
            } else {
                $this->services->deactivate(new DeactivateService($serviceId));

                $this->notices->success(__('Service retired.', 'autowash-manager'));
            }
        } catch (ServiceValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (ServiceNotFoundException) {
            $this->notices->error(__('That service no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    /**
     * Applies a new display order to a branch's catalogue.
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
            $this->services->reorder(
                new ReorderServices($branchId, ServiceFormInput::orderedIdsFrom($positions))
            );

            $this->notices->success(__('Order saved.', 'autowash-manager'));
        } catch (ServiceValidationException | InvalidValueException $e) {
            $this->notices->error($e->getMessage());
        } catch (ServiceNotFoundException) {
            $this->notices->error(__('One of those services no longer exists.', 'autowash-manager'));
        }

        $this->redirectToList($branchId);
    }

    // -----------------------------------------------------------------------
    // Request handling
    // -----------------------------------------------------------------------

    private function authorise(string $action): void
    {
        if (!current_user_can(Capabilities::MANAGE_CATALOG)) {
            wp_die(
                esc_html__('You do not have permission to manage the service catalogue.', 'autowash-manager'),
                esc_html__('Permission denied', 'autowash-manager'),
                ['response' => 403]
            );
        }

        check_admin_referer($action);
    }

    /**
     * @throws BranchNotFoundException
     */
    private function branchCurrency(?BranchId $branchId): Currency
    {
        return $this->branches->get($this->requireBranchId($branchId))->currency();
    }

    /**
     * @throws ServiceNotFoundException
     */
    private function serviceCurrency(ServiceId $serviceId): Currency
    {
        return $this->services->get($serviceId)->currency();
    }

    /**
     * @throws BranchNotFoundException
     */
    private function requireBranchId(?BranchId $branchId): BranchId
    {
        return $branchId ?? throw BranchNotFoundException::withId(BranchId::fromInt(1));
    }

    /**
     * @return array<string, string>
     */
    private function sanitisedPost(): array
    {
        $fields = ['name', 'price', 'duration_minutes', 'description', 'is_public', 'status_action'];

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

    private function postedServiceId(): ?ServiceId
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- authorise() ran check_admin_referer().
        $raw = isset($_POST['service_id']) ? (int) $_POST['service_id'] : 0;

        if ($raw < 1) {
            return null;
        }

        try {
            return ServiceId::fromInt($raw);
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
        $url = admin_url('admin.php?page=' . ServiceScreen::SLUG);

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }

    private function redirectToForm(?ServiceId $serviceId, ?BranchId $branchId): never
    {
        $url = admin_url('admin.php?page=' . ServiceScreen::SLUG);

        $url .= null === $serviceId
            ? '&action=new'
            : '&action=edit&service=' . $serviceId->toInt();

        if (null !== $branchId) {
            $url .= '&branch=' . $branchId->toInt();
        }

        wp_safe_redirect($url);

        exit;
    }
}
