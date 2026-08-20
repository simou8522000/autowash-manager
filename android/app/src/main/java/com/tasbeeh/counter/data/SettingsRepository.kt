package com.tasbeeh.counter.data

import android.content.Context
import androidx.datastore.core.DataStore
import androidx.datastore.preferences.core.Preferences
import androidx.datastore.preferences.core.booleanPreferencesKey
import androidx.datastore.preferences.core.edit
import androidx.datastore.preferences.core.intPreferencesKey
import androidx.datastore.preferences.preferencesDataStore
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.map

private val Context.dataStore: DataStore<Preferences> by preferencesDataStore(name = "settings")

/**
 * Persisted user settings and the in-progress counter value, so the count
 * survives app restarts just like a physical tally counter.
 */
class SettingsRepository(private val context: Context) {

    private object Keys {
        val VIBRATION = booleanPreferencesKey("vibration_enabled")
        val DARK_THEME = booleanPreferencesKey("dark_theme")
        val CURRENT_COUNT = intPreferencesKey("current_count")
        val CURRENT_TARGET = intPreferencesKey("current_target")
    }

    val vibrationEnabled: Flow<Boolean> =
        context.dataStore.data.map { it[Keys.VIBRATION] ?: true }

    val darkTheme: Flow<Boolean> =
        context.dataStore.data.map { it[Keys.DARK_THEME] ?: false }

    val currentCount: Flow<Int> =
        context.dataStore.data.map { it[Keys.CURRENT_COUNT] ?: 0 }

    val currentTarget: Flow<Int> =
        context.dataStore.data.map { it[Keys.CURRENT_TARGET] ?: 0 }

    suspend fun setVibration(enabled: Boolean) {
        context.dataStore.edit { it[Keys.VIBRATION] = enabled }
    }

    suspend fun setDarkTheme(enabled: Boolean) {
        context.dataStore.edit { it[Keys.DARK_THEME] = enabled }
    }

    suspend fun setCurrentCount(count: Int) {
        context.dataStore.edit { it[Keys.CURRENT_COUNT] = count }
    }

    suspend fun setCurrentTarget(target: Int) {
        context.dataStore.edit { it[Keys.CURRENT_TARGET] = target }
    }
}
