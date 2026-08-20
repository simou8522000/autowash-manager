package com.tasbeeh.counter.ui.components

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.spring
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.collectIsPressedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.scale
import androidx.compose.ui.draw.shadow
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import com.tasbeeh.counter.ui.theme.ButtonSilver
import com.tasbeeh.counter.ui.theme.ButtonSilverEdge
import com.tasbeeh.counter.ui.theme.DeviceBlack
import com.tasbeeh.counter.ui.theme.DeviceBlackLight
import com.tasbeeh.counter.ui.theme.GreenGlow
import com.tasbeeh.counter.ui.theme.LcdBackground

/**
 * The tally-counter "device": a rounded black body with a glowing green rim,
 * an LCD showing the count, a small reset knob, and a large press-to-count button.
 */
@Composable
fun CounterDevice(
    count: Int,
    onCount: () -> Unit,
    onReset: () -> Unit,
    modifier: Modifier = Modifier
) {
    Box(
        modifier = modifier
            .fillMaxWidth()
            .clip(RoundedCornerShape(48.dp))
            .background(
                Brush.verticalGradient(
                    listOf(GreenGlow, Color(0xFF2FB23E))
                )
            )
            .padding(10.dp)
    ) {
        Column(
            modifier = Modifier
                .fillMaxWidth()
                .clip(RoundedCornerShape(40.dp))
                .background(
                    Brush.verticalGradient(listOf(DeviceBlackLight, DeviceBlack))
                )
                .padding(horizontal = 24.dp, vertical = 22.dp),
            horizontalAlignment = Alignment.CenterHorizontally
        ) {
            Text(
                text = "TASBEEH COUNTER",
                color = Color(0xFF6E6E6E),
                fontSize = 15.sp,
                fontWeight = FontWeight.Bold,
                letterSpacing = 1.5.sp
            )

            Spacer(Modifier.height(14.dp))

            // LCD panel
            Box(
                modifier = Modifier
                    .fillMaxWidth()
                    .clip(RoundedCornerShape(10.dp))
                    .background(LcdBackground)
                    .border(2.dp, Color(0x33000000), RoundedCornerShape(10.dp))
                    .padding(horizontal = 14.dp, vertical = 14.dp),
                contentAlignment = Alignment.CenterEnd
            ) {
                SevenSegmentDisplay(value = count)
            }

            Spacer(Modifier.height(26.dp))

            // Reset knob (small) + big count button
            Row(
                modifier = Modifier.fillMaxWidth(),
                verticalAlignment = Alignment.CenterVertically,
                horizontalArrangement = Arrangement.Center
            ) {
                BigButton(
                    onClick = onCount,
                    modifier = Modifier.size(150.dp)
                )
                Spacer(Modifier.width(16.dp))
                Column(horizontalAlignment = Alignment.CenterHorizontally) {
                    SmallKnob(onClick = onReset)
                }
            }

            Spacer(Modifier.height(6.dp))
        }
    }
}

@Composable
private fun BigButton(
    onClick: () -> Unit,
    modifier: Modifier = Modifier
) {
    val interaction = remember { MutableInteractionSource() }
    val pressed by interaction.collectIsPressedAsState()
    val scale by animateFloatAsState(
        targetValue = if (pressed) 0.92f else 1f,
        animationSpec = spring(),
        label = "bigButtonScale"
    )

    Box(
        modifier = modifier
            .scale(scale)
            .shadow(10.dp, CircleShape)
            .clip(CircleShape)
            .background(
                Brush.radialGradient(
                    colors = listOf(ButtonSilver, ButtonSilverEdge),
                    radius = 220f
                )
            )
            .border(3.dp, Color(0xFFDDDDDD), CircleShape)
            .clickable(
                interactionSource = interaction,
                indication = null,
                onClick = onClick
            ),
        contentAlignment = Alignment.Center
    ) {
        // subtle brushed-metal center highlight
        Box(
            modifier = Modifier
                .size(120.dp)
                .clip(CircleShape)
                .background(
                    Brush.sweepGradient(
                        listOf(
                            Color(0xFFFFFFFF),
                            Color(0xFFEDEDED),
                            Color(0xFFFFFFFF),
                            Color(0xFFE0E0E0),
                            Color(0xFFFFFFFF)
                        )
                    )
                )
        )
    }
}

@Composable
private fun SmallKnob(onClick: () -> Unit) {
    Box(
        modifier = Modifier
            .size(46.dp)
            .shadow(4.dp, CircleShape)
            .clip(CircleShape)
            .background(
                Brush.radialGradient(listOf(ButtonSilver, ButtonSilverEdge))
            )
            .border(2.dp, Color(0xFFDDDDDD), CircleShape)
            .clickable(onClick = onClick),
        contentAlignment = Alignment.Center
    ) {
        Text(
            text = "↺",
            color = Color(0xFF555555),
            fontSize = 18.sp,
            fontWeight = FontWeight.Bold,
            textAlign = TextAlign.Center
        )
    }
}
