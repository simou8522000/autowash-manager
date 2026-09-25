package com.nourani.awrad

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent

/** Fires at a reminder time: posts the notification and arms the same slot for tomorrow. */
class ReminderReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val slot = intent.getStringExtra(Reminders.EXTRA_SLOT)
            ?.let { name -> Reminders.Slot.entries.firstOrNull { it.name == name } } ?: return
        if (!Reminders.isEnabled(context)) return
        Reminders.show(context, context.getString(slot.title), context.getString(slot.body), id = slot.ordinal + 1)
        Reminders.schedule(context, slot)
    }
}
