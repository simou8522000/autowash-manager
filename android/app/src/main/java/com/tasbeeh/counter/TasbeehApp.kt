package com.tasbeeh.counter

import android.app.Application
import com.tasbeeh.counter.data.AppDatabase
import com.tasbeeh.counter.data.SettingsRepository

/**
 * Application-scoped container for the database and settings, kept simple
 * (manual DI) since the app is small.
 */
class TasbeehApp : Application() {

    val database: AppDatabase by lazy { AppDatabase.get(this) }
    val settings: SettingsRepository by lazy { SettingsRepository(this) }
}
