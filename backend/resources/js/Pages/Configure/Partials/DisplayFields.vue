<script setup>
// Display: what the screen shows, from the schedule to the meeting details.
import SettingRow from '../../../DesignSystem/SettingRow.vue';
import Toggle from '../../../DesignSystem/Toggle.vue';
import Segmented from './Segmented.vue';
import FieldRow from './FieldRow.vue';
import { borderOptions, inputClass, timelineOptions } from './fields';

defineProps({
    form: { type: Object, required: true },
    hasProfile: Boolean,
});
const timelineHelp = (value) => timelineOptions.find((o) => o.value === value)?.help;
</script>

<template>
    <div class="flex flex-col">
        <div class="flex flex-col gap-3 border-b border-line-soft pb-3">
            <FieldRow label="Today's schedule" for="timeline_widget_mode" :help="timelineHelp(form.timeline_widget_mode)" :error="form.errors.timeline_widget_mode">
                <select id="timeline_widget_mode" v-model="form.timeline_widget_mode" :class="inputClass">
                    <option v-for="o in timelineOptions" :key="o.value" :value="o.value">{{ o.label }}</option>
                </select>
            </FieldRow>
            <FieldRow label="Status border" help="The coloured frame around the screen. Large reads best from a corridor.">
                <Segmented v-model="form.border_thickness" :options="borderOptions" label="Status border" />
            </FieldRow>
        </div>

        <SettingRow label="View schedule button" help="A button in the bottom bar that opens today's full schedule.">
            <Toggle v-model="form.view_schedule" label="View schedule button" />
        </SettingRow>
        <SettingRow label="Show meeting titles" help="When off, the reserved text shows instead. Useful when subjects are confidential.">
            <Toggle v-model="form.show_meeting_title" label="Show meeting titles" />
        </SettingRow>
        <SettingRow label="Show the organizer" help="Who booked the meeting, from the calendar event.">
            <Toggle v-model="form.show_organizer" label="Show the organizer" />
        </SettingRow>
        <SettingRow label="Show the meeting location" help="The event's location line in the day schedule. Often a full street address.">
            <Toggle v-model="form.show_meeting_location" label="Show the meeting location" />
        </SettingRow>
        <SettingRow label="All-day events block the room" help="Turn off when the calendar holds all-day notes that are not bookings.">
            <Toggle v-model="form.all_day_events_block" label="All-day events block the room" />
        </SettingRow>
        <!-- The password belongs to the LED toggle, so both sit in one row. -->
        <div :class="['flex flex-col', form.led_enabled && 'pb-3']">
            <SettingRow style="border-bottom: 0" label="Enable device LED strips" help="When enabled, Philips and Qbic displays with LED strips show the colour of the room state: green when free, red when in use, orange when a meeting is about to start or end.">
                <Toggle v-model="form.led_enabled" label="Enable device LED strips" />
            </SettingRow>
            <div v-if="form.led_enabled" class="flex flex-col gap-2 rounded-lg border border-line-soft bg-surface-raised p-3.5">
                <label for="led_password" class="text-[13px] font-medium">
                    Qbic panel password <span class="font-normal text-muted">(optional, Qbic panels only)</span>
                </label>
                <p class="text-xs text-muted">
                    Spacepad sets the LED colour through the panel's built-in settings API, which asks for the
                    panel's admin password. Philips displays don't need a password.
                </p>
                <p class="text-xs text-muted">
                    {{ hasProfile
                        ? 'Leave this empty to use the password from the profile, or the factory password when the profile has none. Only fill it in when the admin password on this panel was changed.'
                        : 'Leave this empty when the panel still has its factory password. Only fill it in when someone changed the admin password on the panel.' }}
                </p>
                <input id="led_password" v-model="form.led_password" type="password" maxlength="64" autocomplete="new-password"
                    placeholder="Factory password" :class="[inputClass, 'max-w-xs']">
                <span v-if="form.errors.led_password" class="text-xs font-medium text-reserved-text">{{ form.errors.led_password }}</span>
            </div>
        </div>
    </div>
</template>
