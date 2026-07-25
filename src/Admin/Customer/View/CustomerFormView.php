<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Customer\View;

use AutoWashManager\Admin\Customer\CustomerController;
use AutoWashManager\Admin\Customer\CustomerScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Customer\Customer;
use AutoWashManager\Domain\Customer\CustomerType;
use AutoWashManager\Domain\Customer\Name\BusinessName;
use AutoWashManager\Domain\Customer\Name\PersonName;

/**
 * The create and edit form.
 *
 * The shape every form in this plugin uses: one view for both, differing only in
 * the heading and whether an identifier is posted.
 *
 * THE POLYMORPHIC NAME, WITHOUT JAVASCRIPT. A customer is a person or an
 * organisation, and the two have different names. Both field groups are rendered
 * and both are posted; the type selector decides which CustomerFormInput reads.
 * That is the same no-JavaScript discipline the reorder controls use elsewhere,
 * and it means the form degrades to something usable rather than something
 * broken. Each group is labelled with the type it belongs to so the choice is
 * legible without any interactivity.
 *
 * AN EDIT MAY CHANGE THE TYPE. An individual who registers a company becomes a
 * business customer — the aggregate supports it explicitly — so the selector is
 * offered on edit too, not just on create.
 *
 * WHAT THE FORM DOES NOT OFFER:
 *
 *   - No delete. There is none (ADR-018), and deactivation lives on the list as
 *     a row action.
 *   - No branch selector on edit. A customer belongs to one branch for the life
 *     of the record; moving them would break the (branch, phone) identity and is
 *     a data-migration concern, not a field edit.
 *   - No vehicles. Vehicle is a separate aggregate root that references this
 *     customer, and its own screen is a later module.
 */
final class CustomerFormView
{
    public function render(Branch $branch, ?Customer $customer): void
    {
        $isEdit   = null !== $customer;
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Customer', 'autowash-manager')
                    : __('Add Customer', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(sprintf('admin.php?page=%s&branch=%d', CustomerScreen::SLUG, $branchId))
            ),
            esc_html__('Back to Customers', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: branch name. */
                    __('Customer of %s.', 'autowash-manager'),
                    $branch->name()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(CustomerController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(CustomerController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="customer_id" value="%s">',
                esc_attr((string) $customer->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->typeRow($isEdit ? $customer->type() : CustomerType::Individual);

        $name = $isEdit ? $customer->name() : null;

        $this->textRow(
            'first_name',
            __('First name', 'autowash-manager'),
            $name instanceof PersonName ? $name->firstName : '',
            __('For an individual customer.', 'autowash-manager')
        );

        $this->textRow(
            'last_name',
            __('Last name', 'autowash-manager'),
            $name instanceof PersonName ? $name->lastName : '',
            __('Optional. For an individual customer.', 'autowash-manager')
        );

        $this->textRow(
            'company_name',
            __('Company name', 'autowash-manager'),
            $name instanceof BusinessName ? $name->displayName() : '',
            __('For a business customer.', 'autowash-manager')
        );

        $this->phoneRow($isEdit ? $customer->phone()->e164 : '');

        $this->textRow(
            'email',
            __('Email', 'autowash-manager'),
            $isEdit ? (string) $customer->email()?->value : '',
            __('Optional.', 'autowash-manager')
        );

        $this->textRow(
            'preferred_language',
            __('Preferred language', 'autowash-manager'),
            $isEdit ? (string) $customer->preferredLanguage() : '',
            __('Optional. A language tag such as "ar" or "en-GB".', 'autowash-manager')
        );

        $this->consentRow($isEdit && $customer->hasMarketingConsent());
        $this->notesRow($isEdit ? (string) $customer->notes() : '');

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Add Customer', 'autowash-manager')
        );

        echo '</form></div>';
    }

    /**
     * The type selector.
     *
     * It decides which name fields are read, which is why it sits above them.
     */
    private function typeRow(CustomerType $current): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-type">%s</label></th><td>'
            . '<select id="awm-type" name="type">'
            . '<option value="%s"%s>%s</option>'
            . '<option value="%s"%s>%s</option>'
            . '</select><p class="description">%s</p></td></tr>',
            esc_html__('Customer type', 'autowash-manager'),
            esc_attr(CustomerType::Individual->value),
            selected(CustomerType::Individual, $current, false),
            esc_html__('Individual', 'autowash-manager'),
            esc_attr(CustomerType::Business->value),
            selected(CustomerType::Business, $current, false),
            esc_html__('Business', 'autowash-manager'),
            esc_html__('Determines which name fields below are used.', 'autowash-manager')
        );
    }

    /**
     * The phone is required because it is the customer's business identity — how
     * the counter recognises a returning client — not merely a way to reach them.
     */
    private function phoneRow(string $value): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-phone">%s <span class="description">%s</span></label></th><td>'
            . '<input type="text" class="regular-text" id="awm-phone" name="phone" value="%s" '
            . 'inputmode="tel" required><p class="description">%s</p></td></tr>',
            esc_html__('Phone', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager'),
            esc_attr($value),
            esc_html__(
                'Identifies this customer at this branch, so it cannot be shared with another.',
                'autowash-manager'
            )
        );
    }

    private function consentRow(bool $granted): void
    {
        printf(
            '<tr><th scope="row">%s</th><td><label for="awm-marketing-consent">'
            . '<input type="checkbox" id="awm-marketing-consent" name="marketing_consent" value="1"%s> %s</label>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Marketing', 'autowash-manager'),
            checked($granted, true, false),
            esc_html__('This customer agreed to receive marketing', 'autowash-manager'),
            esc_html__('Record only what the customer actually agreed to.', 'autowash-manager')
        );
    }

    private function notesRow(string $value): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-notes">%s</label></th><td>'
            . '<textarea id="awm-notes" name="notes" rows="4" class="large-text">%s</textarea>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Notes', 'autowash-manager'),
            esc_textarea($value),
            esc_html__('Optional. Internal only; never shown to the customer.', 'autowash-manager')
        );
    }

    private function textRow(string $name, string $label, string $value, string $description = ''): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-%1$s">%2$s</label></th><td>'
            . '<input type="text" class="regular-text" id="awm-%1$s" name="%1$s" value="%3$s">%4$s</td></tr>',
            esc_attr($name),
            esc_html($label),
            esc_attr($value),
            '' === $description ? '' : '<p class="description">' . esc_html($description) . '</p>'
        );
    }
}
