package com.tasbeeh.counter

import android.content.Context
import android.os.Build
import android.os.Bundle
import android.os.VibrationEffect
import android.os.Vibrator
import android.os.VibratorManager
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Surface
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalContext
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import androidx.lifecycle.viewmodel.compose.viewModel
import com.tasbeeh.counter.ui.MyDhikrsScreen
import com.tasbeeh.counter.ui.TasbeehScreen
import com.tasbeeh.counter.ui.theme.TasbeehTheme
import com.tasbeeh.counter.viewmodel.CounterEvent
import com.tasbeeh.counter.viewmodel.TasbeehViewModel
import kotlinx.coroutines.flow.collectLatest

class MainActivity : ComponentActivity() {

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        hideSystemBars()
        setContent {
            val app = applicationContext as TasbeehApp
            val vm: TasbeehViewModel = viewModel(
                factory = TasbeehViewModel.Factory(app.database.dhikrDao(), app.settings)
            )
            val darkTheme by vm.darkTheme.collectAsStateWithLifecycle()

            TasbeehTheme(darkTheme = darkTheme) {
                Surface(
                    modifier = Modifier.fillMaxSize(),
                    color = MaterialTheme.colorScheme.background
                ) {
                    TasbeehRoot(vm)
                }
            }
        }
    }

    override fun onWindowFocusChanged(hasFocus: Boolean) {
        super.onWindowFocusChanged(hasFocus)
        // Re-hide the bars if the system showed them (e.g. after a swipe).
        if (hasFocus) hideSystemBars()
    }

    /** Immersive full-screen: hide status and navigation bars; a swipe reveals them transiently. */
    private fun hideSystemBars() {
        WindowCompat.setDecorFitsSystemWindows(window, false)
        val controller = WindowInsetsControllerCompat(window, window.decorView)
        controller.hide(WindowInsetsCompat.Type.systemBars())
        controller.systemBarsBehavior =
            WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE
    }
}

private enum class Screen { Counter, MyDhikrs }

@Composable
private fun TasbeehRoot(vm: TasbeehViewModel) {
    val context = LocalContext.current

    val count by vm.count.collectAsStateWithLifecycle()
    val target by vm.target.collectAsStateWithLifecycle()
    val vibrationEnabled by vm.vibrationEnabled.collectAsStateWithLifecycle()
    val darkTheme by vm.darkTheme.collectAsStateWithLifecycle()
    val showSaveDialog by vm.showSaveDialog.collectAsStateWithLifecycle()
    val savedDhikrs by vm.savedDhikrs.collectAsStateWithLifecycle(initialValue = emptyList())

    var screen by rememberSaveable { mutableStateOf(Screen.Counter) }

    // React to one-off counter events with haptics / feedback.
    androidx.compose.runtime.LaunchedEffect(Unit) {
        vm.events.collectLatest { event ->
            when (event) {
                is CounterEvent.Tick ->
                    if (vibrationEnabled) vibrate(context, 30)
                is CounterEvent.RoundCompleted -> {
                    if (vibrationEnabled) vibrate(context, 180)
                    Toast.makeText(
                        context,
                        context.getString(R.string.round_completed, event.target),
                        Toast.LENGTH_SHORT
                    ).show()
                }
                is CounterEvent.Saved ->
                    Toast.makeText(
                        context,
                        context.getString(R.string.count_saved),
                        Toast.LENGTH_SHORT
                    ).show()
            }
        }
    }

    when (screen) {
        Screen.Counter -> TasbeehScreen(
            count = count,
            target = target,
            vibrationEnabled = vibrationEnabled,
            darkTheme = darkTheme,
            showSaveDialog = showSaveDialog,
            onCount = vm::increment,
            onReset = vm::reset,
            onToggleVibration = vm::toggleVibration,
            onToggleTheme = vm::toggleTheme,
            onSetTarget = vm::setTarget,
            onOpenSave = vm::openSaveDialog,
            onDismissSave = vm::dismissSaveDialog,
            onConfirmSave = vm::saveCurrent,
            onOpenMyDhikrs = { screen = Screen.MyDhikrs }
        )
        Screen.MyDhikrs -> MyDhikrsScreen(
            dhikrs = savedDhikrs,
            onBack = { screen = Screen.Counter },
            onLoad = { dhikr ->
                vm.load(dhikr)
                screen = Screen.Counter
            },
            onDelete = vm::delete
        )
    }
}

@Suppress("DEPRECATION")
private fun vibrate(context: Context, durationMs: Long) {
    val vibrator = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
        val manager = context.getSystemService(Context.VIBRATOR_MANAGER_SERVICE) as VibratorManager
        manager.defaultVibrator
    } else {
        context.getSystemService(Context.VIBRATOR_SERVICE) as Vibrator
    }
    if (!vibrator.hasVibrator()) return
    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
        vibrator.vibrate(
            VibrationEffect.createOneShot(durationMs, VibrationEffect.DEFAULT_AMPLITUDE)
        )
    } else {
        vibrator.vibrate(durationMs)
    }
}
