package com.tasbeeh.counter.ui

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.filled.Extension
import androidx.compose.material.icons.filled.Star
import androidx.compose.material.icons.filled.Vibration
import androidx.compose.material.icons.outlined.DarkMode
import androidx.compose.material.icons.outlined.LightMode
import androidx.compose.material3.Button
import androidx.compose.material3.ButtonDefaults
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.tasbeeh.counter.R
import com.tasbeeh.counter.ui.components.CounterDevice
import com.tasbeeh.counter.ui.components.FavoritesDialog
import com.tasbeeh.counter.ui.components.ResetConfirmDialog
import com.tasbeeh.counter.ui.components.SaveDhikrDialog
import com.tasbeeh.counter.ui.components.TopActionButton

@Composable
fun TasbeehScreen(
    count: Int,
    target: Int,
    vibrationEnabled: Boolean,
    darkTheme: Boolean,
    showSaveDialog: Boolean,
    onCount: () -> Unit,
    onReset: () -> Unit,
    onToggleVibration: () -> Unit,
    onToggleTheme: () -> Unit,
    onSetTarget: (Int) -> Unit,
    onOpenSave: () -> Unit,
    onDismissSave: () -> Unit,
    onConfirmSave: (String, Int) -> Unit,
    onOpenMyDhikrs: () -> Unit,
    modifier: Modifier = Modifier
) {
    var showFavorites by remember { mutableStateOf(false) }
    var showReset by remember { mutableStateOf(false) }
    var pendingName by remember { mutableStateOf("") }
    var pendingTarget by remember { mutableStateOf(0) }

    Column(
        modifier = modifier
            .fillMaxSize()
            .background(MaterialTheme.colorScheme.background)
            .safeDrawingPadding()
            .padding(horizontal = 20.dp),
        horizontalAlignment = Alignment.CenterHorizontally
    ) {
        Spacer(Modifier.height(20.dp))

        // Top toolbar
        Row(
            modifier = Modifier.fillMaxWidth(),
            horizontalArrangement = Arrangement.SpaceEvenly
        ) {
            TopActionButton(
                icon = Icons.Filled.Star,
                contentDescription = stringResource(R.string.favorites),
                onClick = { showFavorites = true }
            )
            TopActionButton(
                icon = Icons.Filled.Vibration,
                contentDescription = stringResource(R.string.vibration),
                active = vibrationEnabled,
                onClick = onToggleVibration
            )
            TopActionButton(
                icon = if (darkTheme) Icons.Outlined.LightMode else Icons.Outlined.DarkMode,
                contentDescription = stringResource(R.string.theme),
                active = darkTheme,
                onClick = onToggleTheme
            )
            TopActionButton(
                icon = Icons.Filled.Extension,
                contentDescription = stringResource(R.string.extras),
                onClick = { showFavorites = true }
            )
        }

        Spacer(Modifier.weight(1f))

        // Target / progress hint
        if (target > 0) {
            Text(
                text = "${count % target} / $target",
                color = Color.White,
                fontSize = 16.sp,
                fontWeight = FontWeight.SemiBold
            )
            Spacer(Modifier.height(12.dp))
        }

        CounterDevice(
            count = count,
            onCount = onCount,
            onReset = { showReset = true }
        )

        Spacer(Modifier.weight(1f))

        // Bottom buttons
        Row(
            modifier = Modifier
                .fillMaxWidth()
                .padding(bottom = 24.dp),
            horizontalArrangement = Arrangement.spacedBy(16.dp)
        ) {
            BottomButton(
                text = stringResource(R.string.save),
                onClick = onOpenSave,
                modifier = Modifier.weight(1f)
            )
            BottomButton(
                text = stringResource(R.string.my_dhikrs),
                onClick = onOpenMyDhikrs,
                modifier = Modifier.weight(1f)
            )
        }
    }

    if (showFavorites) {
        FavoritesDialog(
            onDismiss = { showFavorites = false },
            onPick = { name, t ->
                pendingName = name
                pendingTarget = t
                onSetTarget(t)
                showFavorites = false
            }
        )
    }

    if (showReset) {
        ResetConfirmDialog(
            onDismiss = { showReset = false },
            onConfirm = {
                onReset()
                showReset = false
            }
        )
    }

    if (showSaveDialog) {
        SaveDhikrDialog(
            currentCount = count,
            initialName = pendingName,
            initialTarget = if (target > 0) target else pendingTarget,
            onDismiss = onDismissSave,
            onConfirm = onConfirmSave
        )
    }
}

@Composable
private fun BottomButton(
    text: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier
) {
    Button(
        onClick = onClick,
        modifier = modifier.height(56.dp),
        shape = RoundedCornerShape(12.dp),
        colors = ButtonDefaults.buttonColors(
            containerColor = MaterialTheme.colorScheme.primaryContainer,
            contentColor = Color.White
        )
    ) {
        Text(text, fontWeight = FontWeight.Bold, letterSpacing = 1.sp)
    }
}
