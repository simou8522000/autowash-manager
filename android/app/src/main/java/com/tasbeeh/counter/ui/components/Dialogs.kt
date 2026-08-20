package com.tasbeeh.counter.ui.components

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.AssistChip
import androidx.compose.material3.FilterChip
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import com.tasbeeh.counter.R

private val TARGET_OPTIONS = listOf(0, 33, 99, 100, 1000)

/**
 * Dialog to save the current count as a named dhikr with an optional target.
 * [initialName]/[initialTarget] preset the fields (e.g. from a chosen favorite).
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
fun SaveDhikrDialog(
    currentCount: Int,
    initialName: String,
    initialTarget: Int,
    onDismiss: () -> Unit,
    onConfirm: (name: String, target: Int) -> Unit
) {
    var name by remember { mutableStateOf(initialName) }
    var target by remember { mutableIntStateOf(initialTarget) }

    AlertDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            TextButton(onClick = { onConfirm(name, target) }) {
                Text(stringResource(R.string.save))
            }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text(stringResource(R.string.cancel)) }
        },
        title = { Text(stringResource(R.string.save_dhikr_title)) },
        text = {
            Column {
                OutlinedTextField(
                    value = name,
                    onValueChange = { name = it },
                    label = { Text(stringResource(R.string.dhikr_name_hint)) },
                    singleLine = true,
                    modifier = Modifier.fillMaxWidth()
                )
                Text(
                    text = "= $currentCount",
                    modifier = Modifier.padding(top = 8.dp, bottom = 4.dp)
                )
                Text(stringResource(R.string.target_hint), modifier = Modifier.padding(top = 8.dp))
                FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                    TARGET_OPTIONS.forEach { option ->
                        FilterChip(
                            selected = target == option,
                            onClick = { target = option },
                            label = { Text(if (option == 0) "∞" else option.toString()) }
                        )
                    }
                }
            }
        }
    )
}

/** Preset (favorite) dhikrs the user can quickly load into the counter. */
data class PresetDhikr(val nameRes: Int, val target: Int)

val PRESET_DHIKRS = listOf(
    PresetDhikr(R.string.dhikr_subhanallah, 33),
    PresetDhikr(R.string.dhikr_alhamdulillah, 33),
    PresetDhikr(R.string.dhikr_allahuakbar, 34),
    PresetDhikr(R.string.dhikr_lailahaillallah, 100),
    PresetDhikr(R.string.dhikr_astaghfirullah, 100)
)

@OptIn(ExperimentalLayoutApi::class)
@Composable
fun FavoritesDialog(
    onDismiss: () -> Unit,
    onPick: (name: String, target: Int) -> Unit
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            TextButton(onClick = onDismiss) { Text(stringResource(R.string.ok)) }
        },
        title = { Text(stringResource(R.string.favorites)) },
        text = {
            FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp)) {
                PRESET_DHIKRS.forEach { preset ->
                    val label = stringResource(preset.nameRes)
                    AssistChip(
                        onClick = { onPick(label, preset.target) },
                        label = { Text("$label · ${preset.target}") }
                    )
                }
            }
        }
    )
}

@Composable
fun ResetConfirmDialog(
    onDismiss: () -> Unit,
    onConfirm: () -> Unit
) {
    AlertDialog(
        onDismissRequest = onDismiss,
        confirmButton = {
            TextButton(onClick = onConfirm) { Text(stringResource(R.string.reset)) }
        },
        dismissButton = {
            TextButton(onClick = onDismiss) { Text(stringResource(R.string.cancel)) }
        },
        title = { Text(stringResource(R.string.reset_confirm_title)) },
        text = { Text(stringResource(R.string.reset_confirm_message)) }
    )
}
