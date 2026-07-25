<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\ServiceCatalog\View;

use AutoWashManager\Admin\ServiceCatalog\ServiceController;
use AutoWashManager\Admin\ServiceCatalog\ServiceScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\ServiceCatalog\Service;

/**
 * The create and edit form.
 *
 * BranchFormView's shape: one view for both, differing only in the heading and
 * whether an identifier is posted.
 *
 * THE PRICE FIELD SHOWS THE BRANCH'S CURRENCY AND DOES NOT LET IT BE CHANGED.
 * A service is priced in its branch's currency — the Application layer refuses
 * anything else — so offering a currency selector would imply a choice that does
 * not exist. It is displayed beside the amount so the operator knows what they
 * are typing.
 *
 * WHAT THE FORM DOES NOT OFFER:
 *
 *   - No display order. Ordering is expressed once, as a whole sequence, on the
 *     list screen — which is why ReorderServices takes a positional list rather
 *     than a number per service.
 *   - No delete. There is none (ADR-018).
 *   - No branch selector on edit. A service belongs to one branch for life and
 *     the aggregate has no method to move it.
 */
final class ServiceFormView
{
    public function render(Branch $branch, ?Service $service): void
    {
        $isEdit   = null !== $service;
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Service', 'autowash-manager')
                    : __('Add Service', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(sprintf('admin.php?page=%s&branch=%d', ServiceScreen::SLUG, $branchId))
            ),
            esc_html__('Back to Services', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: branch name. */
                    __('Catalogue for %s.', 'autowash-manager'),
                    $branch->name()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(ServiceController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(ServiceController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="service_id" value="%s">',
                esc_attr((string) $service->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->textRow(
            'name',
            __('Name', 'autowash-manager'),
            $isEdit ? $service->name() : '',
            true,
            __('What customers and staff call this service.', 'autowash-manager')
        );

        $this->priceRow(
            $isEdit ? $service->price()->toDecimalString() : '',
            $isEdit ? $service->currency()->code : $branch->currency()->code
        );

        $this->textRow(
            'duration_minutes',
            __('Duration (minutes)', 'autowash-manager'),
            $isEdit ? (string) $service->durationMinutes() : '',
            true,
            __('How long a bay is occupied by this service.', 'autowash-manager')
        );

        $this->descriptionRow($isEdit ? (string) $service->description() : '');
        $this->visibilityRow(!$isEdit || $service->isPublic());

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Create Service', 'autowash-manager')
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

    private function priceRow(string $value, string $currencyCode): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-price">%s <span class="description">%s</span></label></th><td>'
            . '<code>%s</code> <input type="text" class="regular-text code" id="awm-price" name="price" '
            . 'value="%s" inputmode="decimal" required style="width:8em">'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Price', 'autowash-manager'),
            esc_html__('(required)', 'autowash-manager'),
            esc_html($currencyCode),
            esc_attr($value),
            esc_html__('Enter the amount as a decimal, for example 75.00.', 'autowash-manager')
        );
    }

    private function descriptionRow(string $value): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-description">%s</label></th><td>'
            . '<textarea id="awm-description" name="description" rows="4" class="large-text">%s</textarea>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Description', 'autowash-manager'),
            esc_textarea($value),
            esc_html__('Optional. Shown wherever the service is offered.', 'autowash-manager')
        );
    }

    private function visibilityRow(bool $isPublic): void
    {
        printf(
            '<tr><th scope="row">%s</th><td><label for="awm-is-public">'
            . '<input type="checkbox" id="awm-is-public" name="is_public" value="1"%s> %s</label>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Visibility', 'autowash-manager'),
            checked($isPublic, true, false),
            esc_html__('Offer this service to customers', 'autowash-manager'),
            esc_html__('Unchecked, it stays bookable by staff but is hidden from customers.', 'autowash-manager')
        );
    }
}
