import { fireEvent, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import FormErrors, { errorControl } from '@/components/form-errors';
import { Form, formState } from '@/test/inertia';

vi.mock('@inertiajs/react', () => import('@/test/inertia'));

afterEach(() => {
    formState.errors = {};
});

function ItemForm() {
    return (
        <Form action="/items" method="post">
            <FormErrors />
            <label htmlFor="item-name">Name</label>
            <input id="item-name" name="name" />
            <p id="item-name-error">Give the item a name.</p>
            <label htmlFor="item-sku">SKU</label>
            <input id="item-sku" name="sku" />
            <label htmlFor="option-0">Option</label>
            <input id="option-0" name="options[0][name]" />
            <input type="hidden" name="prices_include_tax" value="0" />
            <input
                id="prices-include-tax"
                type="checkbox"
                data-field="prices_include_tax"
                aria-label="Prices include tax"
            />
        </Form>
    );
}

describe('FormErrors', () => {
    it('shows nothing, and moves nothing, without errors', () => {
        render(<ItemForm />);

        expect(screen.queryByRole('alert')).toBeNull();
        expect(document.activeElement).toBe(document.body);
    });

    it('lists every error at once, links each to its field, and focuses the first', () => {
        formState.errors = {
            name: 'Give the item a name.',
            sku: 'A SKU is up to 40 letters.',
            items: 'You can’t do that here.',
        };
        render(<ItemForm />);

        const summary = screen.getByRole('alert');
        expect(summary.textContent).toContain('There are 3 problems');

        // Errors with a field are links to it; the form's own is text.
        expect(
            screen.getByRole('button', { name: 'Give the item a name.' }),
        ).toBeTruthy();
        expect(
            screen.getByRole('button', { name: 'A SKU is up to 40 letters.' }),
        ).toBeTruthy();
        expect(
            screen.queryByRole('button', { name: 'You can’t do that here.' }),
        ).toBeNull();
        expect(summary.textContent).toContain('You can’t do that here.');

        const name = screen.getByLabelText('Name');
        const sku = screen.getByLabelText('SKU');
        expect(document.activeElement).toBe(name);
        expect(name.getAttribute('aria-invalid')).toBe('true');
        expect(name.getAttribute('aria-describedby')).toBe('item-name-error');
        // No message element to link: invalid, but nothing described.
        expect(sku.getAttribute('aria-invalid')).toBe('true');
        expect(sku.getAttribute('aria-describedby')).toBeNull();

        fireEvent.click(
            screen.getByRole('button', { name: 'A SKU is up to 40 letters.' }),
        );
        expect(document.activeElement).toBe(sku);
    });

    it('says "There is a problem" for one, and focuses the summary when no field has it', () => {
        formState.errors = { items: 'This item is archived.' };
        render(<ItemForm />);

        const summary = screen.getByRole('alert');
        expect(summary.textContent).toContain('There is a problem');
        expect(document.activeElement).toBe(summary.parentElement);
    });

    it('takes errors passed in, for forms outside <Form>', () => {
        render(
            <form>
                <FormErrors errors={{ value: 'Enter whole rupees.' }} />
                <input id="limit" data-field="value" aria-label="Limit" />
            </form>,
        );

        expect(screen.getByRole('alert').textContent).toContain(
            'Enter whole rupees.',
        );
        expect(document.activeElement).toBe(screen.getByLabelText('Limit'));
    });
});

describe('errorControl', () => {
    it('finds a field by data-field, by its bracketed name, or by the first under a prefix', () => {
        const { container } = render(<ItemForm />);
        const form = container.querySelector('form');

        expect(errorControl(form, 'prices_include_tax')?.id).toBe(
            'prices-include-tax',
        );
        expect(errorControl(form, 'options.0.name')?.id).toBe('option-0');
        expect(errorControl(form, 'options')?.id).toBe('option-0');
        expect(errorControl(form, 'missing')).toBeNull();
        expect(errorControl(form, 'a"]')).toBeNull();
    });
});
