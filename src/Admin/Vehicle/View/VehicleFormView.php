<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Vehicle\View;

use AutoWashManager\Admin\Vehicle\VehicleController;
use AutoWashManager\Admin\Vehicle\VehicleScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Vehicle\Vehicle;
use AutoWashManager\Domain\Vehicle\VehicleType;

/**
 * The create and edit form.
 *
 * The shape every form in this plugin uses: one view for both, differing only in
 * the heading and whether an identifier is posted.
 *
 * THE OWNER IS ASKED FOR ONCE, AND ONLY ON CREATE. On edit the owner is shown as
 * text, because moving a car between customers is a transfer with its own domain
 * event — it gets its own form, its own nonce and its own button lower down the
 * page, so it can never happen as a side effect of saving a colour correction.
 *
 * ARRIVING WITH AN OWNER ALREADY CHOSEN. When the form is reached from a
 * customer's own row the owner travels in the URL, and the picker is replaced by
 * that customer's name and a hidden field. That is the ordinary route, and it is
 * why the picker does not need to scale: reaching this form cold, with a few
 * hundred customers in the list, is the exception rather than the workflow.
 *
 * WHAT THE FORM DOES NOT OFFER:
 *
 *   - No branch selector. A vehicle takes its branch from its owner; there is no
 *     field for one and the aggregate has no method to change it.
 *   - No delete. There is none (ADR-018); deactivation is a row action.
 *   - No display order. Vehicles have none.
 *   - No status control. Returning a vehicle to service can be refused when its
 *     plate has been taken, so it belongs beside the list where the competing
 *     vehicle is visible.
 */
final class VehicleFormView
{
    /**
     * @param list<Customer> $ownerChoices
     */
    public function render(
        Branch $branch,
        ?Vehicle $vehicle,
        array $ownerChoices,
        ?Customer $owner
    ): void {
        $isEdit   = null !== $vehicle;
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Vehicle', 'autowash-manager')
                    : __('Add Vehicle', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(sprintf('admin.php?page=%s&branch=%d', VehicleScreen::SLUG, $branchId))
            ),
            esc_html__('Back to Vehicles', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: branch name. */
                    __('Vehicle at %s.', 'autowash-manager'),
                    $branch->name()
                )
            )
        );

        if (!$isEdit && [] === $ownerChoices && null === $owner) {
            printf(
                '<div class="notice notice-warning inline"><p>%s</p></div></div>',
                esc_html__(
                    'Register a customer before adding a vehicle — a vehicle belongs to its owner.',
                    'autowash-manager'
                )
            );

            return;
        }

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(VehicleController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(VehicleController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="vehicle_id" value="%s">',
                esc_attr((string) $vehicle->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->ownerRow($isEdit, $ownerChoices, $owner);

        $this->textRow(
            'plate',
            __('Plate', 'autowash-manager'),
            $isEdit ? $vehicle->plate()->display() : '',
            true,
            __('Two vehicles in service at one branch cannot share a plate.', 'autowash-manager')
        );

        $this->typeRow($isEdit ? $vehicle->type() : VehicleType::Car);

        $this->textRow('make', __('Make', 'autowash-manager'), $isEdit ? (string) $vehicle->make() : '');
        $this->textRow('model', __('Model', 'autowash-manager'), $isEdit ? (string) $vehicle->model() : '');

        $this->textRow(
            'model_year',
            __('Year', 'autowash-manager'),
            $isEdit && null !== $vehicle->modelYear() ? (string) $vehicle->modelYear() : ''
        );

        $this->textRow('color', __('Colour', 'autowash-manager'), $isEdit ? (string) $vehicle->color() : '');

        $this->textRow(
            'vin',
            __('VIN', 'autowash-manager'),
            $isEdit ? (string) $vehicle->vin() : '',
            false,
            __('Optional. Up to 17 characters.', 'autowash-manager')
        );

        $this->notesRow($isEdit ? (string) $vehicle->notes() : '');

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Register Vehicle', 'autowash-manager')
        );

        echo '</form>';

        if ($isEdit) {
            $this->renderTransferForm($vehicle, $branchId, $ownerChoices, $owner);
        }

        echo '</div>';
    }

    /**
     * The owner control.
     *
     * On create it is a picker, unless an owner arrived in the URL — then it is
     * that customer's name and a hidden field, because the choice was already
     * made by getting here. On edit it is text: ownership moves only by transfer.
     *
     * @param list<Customer> $choices
     */
    private function ownerRow(bool $isEdit, array $choices, ?Customer $owner): void
    {
        if ($isEdit) {
            printf(
                '<tr><th scope="row">%s</th><td><p class="description">%s</p></td></tr>',
                esc_html__('Owner', 'autowash-manager'),
                esc_html(
                    null === $owner
                        ? __('This vehicle\'s owner is no longer on file.', 'autowash-manager')
                        : sprintf(
                            /* translators: %s: customer name. */
                            __('%s — use Transfer below to change the owner.', 'autowash-manager'),
                            $owner->name()->displayName()
                        )
                )
            );

            return;
        }

        if (null !== $owner) {
            printf(
                '<tr><th scope="row">%s</th><td>%s'
                . '<input type="hidden" name="customer_id" value="%s">'
                . '<p class="description">%s</p></td></tr>',
                esc_html__('Owner', 'autowash-manager'),
                esc_html($owner->name()->displayName()),
                esc_attr((string) $owner->requireId()->toInt()),
                esc_html__('Chosen from the customer you came from.', 'autowash-manager')
            );

            return;
        }

        printf(
            '<tr><th scope="row"><label for="awm-customer-id">%s <span class="description">%s</span>'
            . '</label></th><td><select id="awm-customer-id" name="customer_id" required>',
            esc_html__('Owner', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager')
        );

        printf('<option value="">%s</option>', esc_html__('— Select a customer —', 'autowash-manager'));

        foreach ($choices as $customer) {
            printf(
                '<option value="%s">%s</option>',
                esc_attr((string) $customer->requireId()->toInt()),
                esc_html($customer->name()->displayName())
            );
        }

        printf(
            '</select><p class="description">%s</p></td></tr>',
            esc_html__('The vehicle takes its branch from its owner.', 'autowash-manager')
        );
    }

    /**
     * The transfer form.
     *
     * A separate form with its own nonce and its own action, deliberately placed
     * after the save button: moving a car to another customer is a decision, not
     * a field. Only customers at this branch are offered, because a cross-branch
     * transfer is refused — the service says so, and offering the choice would
     * invite an error the operator cannot resolve.
     *
     * @param list<Customer> $choices
     */
    private function renderTransferForm(
        Vehicle $vehicle,
        int $branchId,
        array $choices,
        ?Customer $currentOwner
    ): void {
        $available = array_values(array_filter(
            $choices,
            static fn (Customer $c): bool => null === $currentOwner
                || !$c->requireId()->equals($currentOwner->requireId())
        ));

        if ([] === $available) {
            return;
        }

        printf('<h2>%s</h2>', esc_html__('Transfer ownership', 'autowash-manager'));

        printf(
            '<p class="description">%s</p>',
            esc_html__(
                'Moves this vehicle to another customer at this branch. Its bookings stay with the vehicle.',
                'autowash-manager'
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(VehicleController::ACTION_TRANSFER);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="vehicle_id" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(VehicleController::ACTION_TRANSFER),
            esc_attr((string) $vehicle->requireId()->toInt()),
            esc_attr((string) $branchId)
        );

        printf(
            '<label class="screen-reader-text" for="awm-new-owner">%s</label>',
            esc_html__('New owner', 'autowash-manager')
        );

        echo '<select id="awm-new-owner" name="new_owner_id">';

        printf('<option value="">%s</option>', esc_html__('— Select a customer —', 'autowash-manager'));

        foreach ($available as $customer) {
            printf(
                '<option value="%s">%s</option>',
                esc_attr((string) $customer->requireId()->toInt()),
                esc_html($customer->name()->displayName())
            );
        }

        echo '</select> ';

        submit_button(__('Transfer', 'autowash-manager'), 'secondary', 'submit', false);

        echo '</form>';
    }

    private function typeRow(VehicleType $current): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-type">%s</label></th><td>'
            . '<select id="awm-type" name="type">',
            esc_html__('Type', 'autowash-manager')
        );

        foreach (VehicleType::cases() as $type) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($type->value),
                selected($type, $current, false),
                esc_html(ucfirst($type->value))
            );
        }

        echo '</select></td></tr>';
    }

    private function notesRow(string $value): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-notes">%s</label></th><td>'
            . '<textarea id="awm-notes" name="notes" rows="4" class="large-text">%s</textarea>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Notes', 'autowash-manager'),
            esc_textarea($value),
            esc_html__('Optional. Internal only.', 'autowash-manager')
        );
    }

    private function textRow(
        string $name,
        string $label,
        string $value,
        bool $required = false,
        string $description = ''
    ): void {
        printf(
            '<tr><th scope="row"><label for="awm-%1$s">%2$s%3$s</label></th><td>'
            . '<input type="text" class="regular-text" id="awm-%1$s" name="%1$s" value="%4$s"%5$s>%6$s</td></tr>',
            esc_attr($name),
            esc_html($label),
            $required ? ' <span class="description">' . esc_html__('(required)', 'autowash-manager') . '</span>' : '',
            esc_attr($value),
            $required ? ' required' : '',
            '' === $description ? '' : '<p class="description">' . esc_html($description) . '</p>'
        );
    }
}
