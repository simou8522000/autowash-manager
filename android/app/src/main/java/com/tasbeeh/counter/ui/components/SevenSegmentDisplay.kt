package com.tasbeeh.counter.ui.components

import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import com.tasbeeh.counter.ui.theme.LcdSegmentOff
import com.tasbeeh.counter.ui.theme.LcdSegmentOn

/**
 * A retro seven-segment LCD number display, mimicking a physical tally counter.
 * Renders [value] right-aligned across [digits] cells; unused leading cells show
 * the faint "off" segments so it reads like a real LCD panel.
 */
@Composable
fun SevenSegmentDisplay(
    value: Int,
    modifier: Modifier = Modifier,
    digits: Int = 5,
    digitWidth: Dp = 34.dp,
    digitHeight: Dp = 60.dp,
    onColor: Color = LcdSegmentOn,
    offColor: Color = LcdSegmentOff
) {
    val text = value.coerceAtLeast(0).toString().takeLast(digits)
    val padded = text.padStart(digits, ' ')

    Row(modifier = modifier) {
        padded.forEachIndexed { index, ch ->
            Canvas(
                modifier = Modifier
                    .width(digitWidth)
                    .height(digitHeight)
            ) {
                val segments = if (ch == ' ') NO_SEGMENTS else SEGMENT_MAP[ch] ?: NO_SEGMENTS
                drawDigit(segments, onColor, offColor)
            }
            if (index < padded.lastIndex) Spacer(Modifier.width(6.dp))
        }
    }
}

private val NO_SEGMENTS = booleanArrayOf(false, false, false, false, false, false, false)

// Segment order: a(top), b(top-right), c(bottom-right), d(bottom),
// e(bottom-left), f(top-left), g(middle)
private val SEGMENT_MAP: Map<Char, BooleanArray> = mapOf(
    '0' to booleanArrayOf(true, true, true, true, true, true, false),
    '1' to booleanArrayOf(false, true, true, false, false, false, false),
    '2' to booleanArrayOf(true, true, false, true, true, false, true),
    '3' to booleanArrayOf(true, true, true, true, false, false, true),
    '4' to booleanArrayOf(false, true, true, false, false, true, true),
    '5' to booleanArrayOf(true, false, true, true, false, true, true),
    '6' to booleanArrayOf(true, false, true, true, true, true, true),
    '7' to booleanArrayOf(true, true, true, false, false, false, false),
    '8' to booleanArrayOf(true, true, true, true, true, true, true),
    '9' to booleanArrayOf(true, true, true, true, false, true, true)
)

private fun DrawScope.drawDigit(segments: BooleanArray, onColor: Color, offColor: Color) {
    val w = size.width
    val h = size.height
    val t = w * 0.16f // segment thickness
    val pad = t * 0.7f
    val midY = h / 2f

    fun horizontal(cx1: Float, cy: Float, cx2: Float): Path = Path().apply {
        moveTo(cx1, cy)
        lineTo(cx1 + t / 2f, cy - t / 2f)
        lineTo(cx2 - t / 2f, cy - t / 2f)
        lineTo(cx2, cy)
        lineTo(cx2 - t / 2f, cy + t / 2f)
        lineTo(cx1 + t / 2f, cy + t / 2f)
        close()
    }

    fun vertical(cx: Float, cy1: Float, cy2: Float): Path = Path().apply {
        moveTo(cx, cy1)
        lineTo(cx + t / 2f, cy1 + t / 2f)
        lineTo(cx + t / 2f, cy2 - t / 2f)
        lineTo(cx, cy2)
        lineTo(cx - t / 2f, cy2 - t / 2f)
        lineTo(cx - t / 2f, cy1 + t / 2f)
        close()
    }

    val left = pad
    val right = w - pad
    val top = pad
    val bottom = h - pad

    val paths = listOf(
        horizontal(left, top, right),                 // a
        vertical(right, top, midY),                   // b
        vertical(right, midY, bottom),                // c
        horizontal(left, bottom, right),              // d
        vertical(left, midY, bottom),                 // e
        vertical(left, top, midY),                    // f
        horizontal(left, midY, right)                 // g
    )

    paths.forEachIndexed { i, path ->
        drawPath(path, color = if (segments[i]) onColor else offColor)
    }
}
