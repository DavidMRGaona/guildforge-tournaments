<script setup lang="ts">
import { useI18n } from 'vue-i18n';
import CheckboxField from './CheckboxField.vue';

/**
 * The consent of whoever has no account, the same in every guest form. The privacy policy is linked
 * only while the site has it published; without it, the box says what this form needs the data for.
 */
defineProps<{
    id: string;
    /** Where the policy is read (null while there is none published) */
    policyUrl: string | null;
    /** The whole sentence of the box without a policy */
    withoutPolicy: string;
    error?: string | undefined;
    disabled?: boolean;
}>();

const accepted = defineModel<boolean>({ required: true });

const { t } = useI18n();
</script>

<template>
    <div>
        <CheckboxField
            :id="id"
            v-model="accepted"
            required
            :disabled="disabled"
            :aria-invalid="!!error"
            :aria-describedby="error ? `${id}-error` : undefined"
        >
            <span class="text-base-muted">
                <template v-if="policyUrl">
                    {{ t('tournaments.public.gdpr_consent') }}
                    <a
                        :href="policyUrl"
                        target="_blank"
                        class="text-primary underline hover:no-underline"
                    >
                        {{ t('tournaments.public.privacy_policy') }}
                    </a>
                </template>
                <template v-else>{{ withoutPolicy }}</template>
                <span class="text-error" aria-label="required"> *</span>
            </span>
        </CheckboxField>
        <p v-if="error" :id="`${id}-error`" class="mt-1 text-sm text-error" role="alert">
            {{ error }}
        </p>
    </div>
</template>
