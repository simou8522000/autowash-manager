<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\WashBay\View;

use AutoWashManager\Admin\WashBay\WashBayController;
use AutoWashManager\Admin\WashBay\WashBayScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\WashBay\WashBay;

/**
 * The create and edit form.
 *
 * The shape every form in this plugin uses: one view for both, differing only in
 * the heading and whether an identifier is posted.
 *
 * ONE FIELD, WHICH IS THE WHOLE EDITABLE SURFACE OF A BAY. A bay is a place work
 * happens; all it needs is something to call it on a schedule.
 *
 * WHAT THE FORM DOES NOT OFFER:
 *
 *   - No display order. Ordering is expressed once, as a whole sequence, on the
 *     list screen — which is why ReorderWashBays takes a positional list rather
 *     than a number per bay.
 *   - No status control. Taking a bay out of service is a row action, because
 *     returning it can be refused and that refusal belongs beside the list where
 *     the competing label is visible.
 *   - No delete. There is none (ADR-018).
 *   - No branch selector on edit. A bay is physically at one location for the
 *     life of the record and the aggregate has no method to move it.
 *   - No availability windows, occupancy or equipment. Those belong to the
 *     scheduling module, and a field here would promise something the domain does
 *     not hold.
 */
final class WashBayFormView
{
    public function render(Branch $branch, ?WashBay $washBay): void
    {
        $isEdit   = null !== $washBay;
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Wash Bay', 'autowash-manager')
                    : __('Add Wash Bay', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(sprintf('admin.php?page=%s&branch=%d', WashBayScreen::SLUG, $branchId))
            ),
            esc_html__('Back to Wash Bays', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: branch name. */
                    __('Wash bays at %s.', 'autowash-manager'),
                    $branch->name()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(WashBayController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(WashBayController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="wash_bay_id" value="%s">',
                esc_attr((string) $washBay->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->textRow(
            'name',
            __('Label', 'autowash-manager'),
            $isEdit ? $washBay->name() : '',
            true,
            __(
                'What staff call this bay, such as "Bay 1". Two bays in service cannot share a label.',
                'autowash-manager'
            )
        );

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Create Wash Bay', 'autowash-manager')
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
}
