<?php

declare(strict_types=1);

namespace AutoWashManager\Admin\Staff\View;

use AutoWashManager\Admin\Staff\StaffController;
use AutoWashManager\Admin\Staff\StaffScreen;
use AutoWashManager\Domain\Branch\Branch;
use AutoWashManager\Domain\Staff\Staff;

/**
 * The create and edit form.
 *
 * BranchFormView's and ServiceFormView's shape: one view for both, differing only
 * in the heading and whether an identifier is posted.
 *
 * TWO FIELDS, WHICH IS THE WHOLE AGGREGATE. Staff answers one question — who is
 * on this branch's roster — so the form asks for a name and, optionally, a
 * number to reach them on.
 *
 * WHAT THE FORM DOES NOT OFFER:
 *
 *   - No display order. Ordering is expressed once, as a whole sequence, on the
 *     list screen — which is why ReorderStaff takes a positional list rather
 *     than a number per person.
 *   - No delete. There is none (ADR-018).
 *   - No branch selector on edit. Someone works at one branch for the life of
 *     this record and the aggregate has no method to move them; a transfer has
 *     consequences a field edit would silently bury.
 *   - No shifts, skills, pay or WordPress account. Each belongs to a later
 *     module, and a disabled field promising one would be a claim the domain
 *     does not support.
 */
final class StaffFormView
{
    public function render(Branch $branch, ?Staff $staff): void
    {
        $isEdit   = null !== $staff;
        $branchId = $branch->requireId()->toInt();

        echo '<div class="wrap">';

        printf(
            '<h1 class="wp-heading-inline">%s</h1>',
            esc_html(
                $isEdit
                    ? __('Edit Staff Member', 'autowash-manager')
                    : __('Add Staff Member', 'autowash-manager')
            )
        );

        printf(
            ' <a href="%s" class="page-title-action">%s</a>',
            esc_url(
                admin_url(sprintf('admin.php?page=%s&branch=%d', StaffScreen::SLUG, $branchId))
            ),
            esc_html__('Back to Staff', 'autowash-manager')
        );

        echo '<hr class="wp-header-end">';

        printf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: branch name. */
                    __('Roster for %s.', 'autowash-manager'),
                    $branch->name()
                )
            )
        );

        printf('<form method="post" action="%s">', esc_url(admin_url('admin-post.php')));

        wp_nonce_field(StaffController::ACTION_SAVE);

        printf(
            '<input type="hidden" name="action" value="%s">'
            . '<input type="hidden" name="branch_id" value="%s">',
            esc_attr(StaffController::ACTION_SAVE),
            esc_attr((string) $branchId)
        );

        if ($isEdit) {
            printf(
                '<input type="hidden" name="staff_id" value="%s">',
                esc_attr((string) $staff->requireId()->toInt())
            );
        }

        echo '<table class="form-table" role="presentation"><tbody>';

        $this->textRow(
            'full_name',
            __('Name', 'autowash-manager'),
            $isEdit ? $staff->fullName() : '',
            true,
            __('The name colleagues and customers know this person by.', 'autowash-manager')
        );

        $this->phoneRow($isEdit && $staff->hasPhone() ? (string) $staff->phone() : '');

        echo '</tbody></table>';

        submit_button(
            $isEdit
                ? __('Save Changes', 'autowash-manager')
                : __('Add Staff Member', 'autowash-manager')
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

    /**
     * Clearing this field is a real change, not an omission: it means the branch
     * no longer holds a number for this person, and the aggregate records it.
     */
    private function phoneRow(string $value): void
    {
        printf(
            '<tr><th scope="row"><label for="awm-phone">%s</label></th><td>'
            . '<input type="text" class="regular-text" id="awm-phone" name="phone" value="%s" '
            . 'inputmode="tel"><p class="description">%s</p></td></tr>',
            esc_html__('Phone', 'autowash-manager'),
            esc_attr($value),
            esc_html__('Optional. Clearing it removes the number on file.', 'autowash-manager')
        );
    }
}
