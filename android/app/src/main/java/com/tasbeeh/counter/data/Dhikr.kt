package com.tasbeeh.counter.data

import androidx.room.Entity
import androidx.room.PrimaryKey

/**
 * A saved dhikr entry: a name, the count reached, and an optional target
 * (e.g. 33, 99, 100) used to signal round completion.
 */
@Entity(tableName = "dhikrs")
data class Dhikr(
    @PrimaryKey(autoGenerate = true) val id: Long = 0,
    val name: String,
    val count: Int,
    val target: Int = 0,
    val updatedAt: Long = System.currentTimeMillis()
)
