<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Branch\View;

use AutoWashManager\Admin\Branch\BranchController;
use AutoWashManager\Admin\Branch\BranchScreen;
use AutoWashManager\Domain\Branch\Branch;

/**
 * The create and edit form.
 *
 * ONE VIEW FOR BOTH, because they differ in exactly two ways: the heading, and
 * whether a hidden identifier is posted. Two nearly identical templates would
 * drift the first time a field was added to one of them.
 *
 * WHAT THE FORM DOES NOT OFFER is as deliberate as what it does:
 *
 *   - No slug field on edit. A slug is permanent once anything references the
 *     branch and the aggregate has no method to change it, so showing the field
 *     would imply an operation the domain refuses. It is displayed read-only.
 *   - No delete button. There is no delete (ADR-018).
 *   - No "default branch" toggle. Which branch is default has consequences for
 *     deactivation and seeding; it is not a checkbox on a details form.
 *   - No opening hours. WeeklySchedule is seven days of ranges and deserves its
 *     own screen rather than being crammed into the bottom of this one.
 *
 * Currency is editable but may be refused: the aggregate consults the guard and
 * declines once financial records exist. The form says so before the operator
 * tries, and the refusal is still enforced server-side.
 */
final class BranchFormView
{
    public function render(?Branch $branch): void
    {
        $isEdit = null !== $branch;

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Branch', 'autowash-manager')
                    : __('Add Branch', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(admin_url('admin.php?page=' . BranchScreen::SLUG)),
            esc_html__('Back to Branches', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<form method="post" action="%s">',
            esc_url(admin_url('admin-post.php'))
        );

        wp_nonce_field(BranchController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">',
            esc_attr(BranchController::ACTION_SAVE)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="branch_id" value="%s">',
                esc_attr((string) $branch->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->textRow(
            'name',
            __('Name', 'autowash-manager'),
            $isEdit ? $branch->name() : '',
            true,
            __('The location as staff and customers refer to it.', 'autowash-manager')
        );

        if ($isEdit) {
            $this->readOnlyRow(
                __('Identifier', 'autowash-manager'),
                $branch->slug()->value,
                __('Permanent: it identifies this branch in links and records.', 'autowash-manager')
            );
        }

        $this->timezoneRow($isEdit ? $branch->timezone()->identifier : $this->siteTimezone());
        $this->currencyRow($isEdit ? $branch->currency()->code : 'USD', $isEdit);

        if ($isEdit) {
            $this->textRow(
                'phone',
                __('Phone', 'autowash-manager'),
                (string) ($branch->phone()?->e164 ?? ''),
                false,
                __('Include the country code, for example +966 50 000 0000.', 'autowash-manager')
            );

            $this->textRow(
                'email',
                __('Email', 'autowash-manager'),
                (string) ($branch->email()?->value ?? ''),
                false
            );

            $lines = $branch->addressLines();

            $this->textRow('address_line_1', __('Address line 1', 'autowash-manager'), $lines[0] ?? '');
            $this->textRow('address_line_2', __('Address line 2', 'autowash-manager'), $lines[1] ?? '');
            $this->textRow('city', __('City', 'autowash-manager'), (string) $branch->city());
            $this->textRow(
                'country_code',
                __('Country code', 'autowash-manager'),
                (string) $branch->countryCode(),
                false,
                __('Two letters, for example SA.', 'autowash-manager')
            );
        }

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Create Branch', 'autowash-manager')
        );

        echo '</form></div>';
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

    private function readOnlyRow(string $label, string $value, string $description): void
    {
        printf(
            '<tr><th scope="row">%s</th><td><code>%s</code><p class="description">%s</p></td></tr>',
            esc_html($label),
            esc_html($value),
            esc_html($description)
        );
    }

    private function timezoneRow(string $selected): void
    {
        echo '<tr><th scope="row"><label for="awm-timezone">';
        echo esc_html__('Timezone', 'autowash-manager');
        echo '</label></th><td>';

        echo '<select id="awm-timezone" name="timezone" class="regular-text" required>';

        foreach (timezone_identifiers_list() as $identifier) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($identifier),
                selected($identifier, $selected, false),
                esc_html($identifier)
            );
        }

        echo '</select>';

        printf(
            '<p class="description">%s</p>',
            esc_html__('Booking times are stored in UTC and shown in this timezone.', 'autowash-manager')
        );

        echo '</td></tr>';
    }

    /**
     * Currency is a free text field, not a dropdown.
     *
     * Currency deliberately accepts any well-formed ISO code and assumes the
     * standard exponent for ones it does not list, because "rejecting unknown
     * codes would make the plugin unusable in markets we have not explicitly
     * enumerated". A select built from the class's internal table would
     * reimpose exactly the restriction the domain refused, and would do it in
     * the layer least able to justify it.
     */
    private function currencyRow(string $selected, bool $isEdit): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-currency">%s</label></th><td>'
            . '<input type="text" id="awm-currency" name="currency" value="%s" '
            . 'maxlength="3" size="5" class="code" style="text-transform:uppercase" required>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Currency', 'autowash-manager'),
            esc_attr($selected),
            esc_html(
                $isEdit
                    ? __('Three-letter ISO code. Locked once this branch has bookings.', 'autowash-manager')
                    : __('Three-letter ISO code, for example SAR.', 'autowash-manager')
            )
        );
    }

    /**
     * The site's own timezone, as the default for a new branch.
     *
     * An operator adding their first location is almost always in it, so
     * pre-selecting the site timezone removes a decision from the common case
     * without hiding it.
     */
    private function siteTimezone(): string
    {
        $timezone = wp_timezone_string();

        return str_contains($timezone, '/') ? $timezone : 'UTC';
    }
}
