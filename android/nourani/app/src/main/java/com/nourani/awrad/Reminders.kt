package com.nourani.awrad

import android.app.AlarmManager
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.os.Build
import androidx.annotation.StringRes
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import java.util.Calendar

/** Daily reminder settings and their AlarmManager schedule. */
object Reminders {

    enum class Slot(val key: String, val defaultTime: String, @StringRes val title: Int, @StringRes val body: Int) {
        FAJR("fajr", "05:30", R.string.reminder_fajr_title, R.string.reminder_fajr_body),
        ASR("asr", "15:45", R.string.reminder_asr_title, R.string.reminder_asr_body),
        MAGHRIB("maghrib", "18:15", R.string.reminder_maghrib_title, R.string.reminder_maghrib_body),
    }

    const val EXTRA_SLOT = "slot"
    private const val CHANNEL_ID = "daily_reminders"
    private const val PREFS = "reminders"
    private const val KEY_ENABLED = "enabled"

    private fun prefs(context: Context) = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    fun save(context: Context, enabled: Boolean, times: Map<Slot, String>) {
        prefs(context).edit().apply {
            putBoolean(KEY_ENABLED, enabled)
            times.forEach { (slot, time) -> if (parseTime(time) != null) putString(slot.key, time) }
        }.apply()
        scheduleAll(context)
    }

    fun isEnabled(context: Context) = prefs(context).getBoolean(KEY_ENABLED, false)

    /** (Re)arms or cancels every slot from the saved settings. */
    fun scheduleAll(context: Context) {
        val enabled = isEnabled(context)
        Slot.entries.forEach { if (enabled) schedule(context, it) else cancel(context, it) }
    }

    fun schedule(context: Context, slot: Slot) {
        val (hour, minute) = parseTime(prefs(context).getString(slot.key, null)) ?: parseTime(slot.defaultTime)!!
        val next = Calendar.getInstance().apply {
            set(Calendar.HOUR_OF_DAY, hour)
            set(Calendar.MINUTE, minute)
            set(Calendar.SECOND, 0)
            set(Calendar.MILLISECOND, 0)
            if (timeInMillis <= System.currentTimeMillis()) add(Calendar.DAY_OF_YEAR, 1)
        }.timeInMillis

        val alarms = context.getSystemService(AlarmManager::class.java)
        val operation = pendingIntent(context, slot)
        if (Build.VERSION.SDK_INT < 31 || alarms.canScheduleExactAlarms()) {
            alarms.setExactAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
        } else {
            alarms.setAndAllowWhileIdle(AlarmManager.RTC_WAKEUP, next, operation)
        }
    }

    private fun cancel(context: Context, slot: Slot) {
        context.getSystemService(AlarmManager::class.java).cancel(pendingIntent(context, slot))
    }

    private fun pendingIntent(context: Context, slot: Slot): PendingIntent =
        PendingIntent.getBroadcast(
            context,
            slot.ordinal,
            Intent(context, ReminderReceiver::class.java).putExtra(EXTRA_SLOT, slot.name),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )

    private fun parseTime(value: String?): Pair<Int, Int>? {
        val parts = value?.split(":") ?: return null
        val hour = parts.getOrNull(0)?.toIntOrNull() ?: return null
        val minute = parts.getOrNull(1)?.toIntOrNull() ?: return null
        return if (hour in 0..23 && minute in 0..59) hour to minute else null
    }

    fun ensureChannel(context: Context) {
        if (Build.VERSION.SDK_INT < 26) return
        val channel = NotificationChannel(CHANNEL_ID, context.getString(R.string.channel_name), NotificationManager.IMPORTANCE_HIGH)
            .apply { description = context.getString(R.string.channel_description) }
        context.getSystemService(NotificationManager::class.java).createNotificationChannel(channel)
    }

    fun notificationsAllowed(context: Context): Boolean =
        NotificationManagerCompat.from(context).areNotificationsEnabled()

    fun show(context: Context, title: String, body: String, id: Int = title.hashCode()) {
        if (!notificationsAllowed(context)) return
        ensureChannel(context)
        val open = PendingIntent.getActivity(
            context,
            0,
            Intent(context, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
        )
        val notification = NotificationCompat.Builder(context, CHANNEL_ID)
            .setSmallIcon(R.drawable.ic_notification)
            .setColor(ContextCompat.getColor(context, R.color.gold))
            .setContentTitle(title)
            .setContentText(body)
            .setPriority(NotificationCompat.PRIORITY_HIGH)
            .setCategory(NotificationCompat.CATEGORY_REMINDER)
            .setContentIntent(open)
            .setAutoCancel(true)
            .build()
        try {
            NotificationManagerCompat.from(context).notify(id, notification)
        } catch (_: SecurityException) {
            // Permission revoked between the check and the post.
        }
    }
}
