package com.tasbeeh.counter.viewmodel

import androidx.lifecycle.ViewModel
import androidx.lifecycle.ViewModelProvider
import androidx.lifecycle.viewModelScope
import com.tasbeeh.counter.data.Dhikr
import com.tasbeeh.counter.data.DhikrDao
import com.tasbeeh.counter.data.SettingsRepository
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.receiveAsFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch

/** One-off events the UI reacts to (haptics / feedback) but shouldn't re-fire on recomposition. */
sealed interface CounterEvent {
    /** A normal single increment tick. */
    data object Tick : CounterEvent
    /** The count crossed a multiple of the current target (round completed). */
    data class RoundCompleted(val target: Int) : CounterEvent
    /** The current count was saved as a dhikr. */
    data object Saved : CounterEvent
}

class TasbeehViewModel(
    private val dao: DhikrDao,
    private val settings: SettingsRepository
) : ViewModel() {

    val count: StateFlow<Int> =
        settings.currentCount.stateIn(viewModelScope, SharingStarted.Eagerly, 0)

    val target: StateFlow<Int> =
        settings.currentTarget.stateIn(viewModelScope, SharingStarted.Eagerly, 0)

    val vibrationEnabled: StateFlow<Boolean> =
        settings.vibrationEnabled.stateIn(viewModelScope, SharingStarted.Eagerly, true)

    val darkTheme: StateFlow<Boolean> =
        settings.darkTheme.stateIn(viewModelScope, SharingStarted.Eagerly, false)

    val savedDhikrs: Flow<List<Dhikr>> = dao.observeAll()

    private val _events = Channel<CounterEvent>(Channel.BUFFERED)
    val events: Flow<CounterEvent> = _events.receiveAsFlow()

    private val _showSaveDialog = MutableStateFlow(false)
    val showSaveDialog: StateFlow<Boolean> = _showSaveDialog.asStateFlow()

    fun increment() {
        viewModelScope.launch {
            val next = count.value + 1
            settings.setCurrentCount(next)
            val t = target.value
            if (t > 0 && next % t == 0) {
                _events.send(CounterEvent.RoundCompleted(t))
            } else {
                _events.send(CounterEvent.Tick)
            }
        }
    }

    fun reset() {
        viewModelScope.launch { settings.setCurrentCount(0) }
    }

    fun setTarget(newTarget: Int) {
        viewModelScope.launch { settings.setCurrentTarget(newTarget) }
    }

    fun toggleVibration() {
        viewModelScope.launch { settings.setVibration(!vibrationEnabled.value) }
    }

    fun toggleTheme() {
        viewModelScope.launch { settings.setDarkTheme(!darkTheme.value) }
    }

    fun openSaveDialog() { _showSaveDialog.value = true }
    fun dismissSaveDialog() { _showSaveDialog.value = false }

    fun saveCurrent(name: String, target: Int) {
        viewModelScope.launch {
            dao.insert(
                Dhikr(
                    name = name.ifBlank { "Dhikr" },
                    count = count.value,
                    target = target
                )
            )
            _showSaveDialog.value = false
            _events.send(CounterEvent.Saved)
        }
    }

    /** Load a saved dhikr back into the active counter to continue it. */
    fun load(dhikr: Dhikr) {
        viewModelScope.launch {
            settings.setCurrentCount(dhikr.count)
            settings.setCurrentTarget(dhikr.target)
        }
    }

    fun delete(dhikr: Dhikr) {
        viewModelScope.launch { dao.delete(dhikr) }
    }

    class Factory(
        private val dao: DhikrDao,
        private val settings: SettingsRepository
    ) : ViewModelProvider.Factory {
        @Suppress("UNCHECKED_CAST")
        override fun <T : ViewModel> create(modelClass: Class<T>): T {
            return TasbeehViewModel(dao, settings) as T
        }
    }
}
