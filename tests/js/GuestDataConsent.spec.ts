import { describe, expect, it } from 'vitest';
import { mount, type VueWrapper } from '@vue/test-utils';
import GuestDataConsent from '../../resources/js/components/form/GuestDataConsent.vue';

const policy = 'https://example.org/politica-de-privacidad';

function mountConsent(props: { policyUrl?: string | null; error?: string } = {}): VueWrapper {
    return mount(GuestDataConsent, {
        props: {
            id: 'consent',
            modelValue: false,
            policyUrl: null,
            withoutPolicy: 'Acepto el tratamiento de mis datos para lo que toque',
            ...props,
        },
    });
}

function labelText(wrapper: VueWrapper): string {
    return wrapper.get('label[for="consent"]').text().replace(/\s+/g, ' ');
}

describe('GuestDataConsent', () => {
    it('links the policy while it is published', () => {
        const wrapper = mountConsent({ policyUrl: policy });

        expect(labelText(wrapper)).toBe(
            'Acepto el tratamiento de mis datos según la política de privacidad *'
        );
        expect(wrapper.get(`a[href="${policy}"]`).attributes('target')).toBe('_blank');
    });

    it('says what the form is for, without a link, when there is no policy to read', () => {
        const wrapper = mountConsent();

        expect(labelText(wrapper)).toBe('Acepto el tratamiento de mis datos para lo que toque *');
        expect(wrapper.find('a').exists()).toBe(false);
    });

    it('is required and tells its error to whoever cannot see it', async () => {
        const wrapper = mountConsent({ error: 'Falta la casilla' });

        const input = wrapper.get('input#consent');
        expect(input.attributes('required')).toBeDefined();
        expect(input.attributes('aria-invalid')).toBe('true');
        expect(input.attributes('aria-describedby')).toBe('consent-error');
        expect(wrapper.get('#consent-error').text()).toBe('Falta la casilla');
        expect(wrapper.get('#consent-error').attributes('role')).toBe('alert');

        await input.setValue(true);
        expect(wrapper.emitted('update:modelValue')).toEqual([[true]]);
    });
});
