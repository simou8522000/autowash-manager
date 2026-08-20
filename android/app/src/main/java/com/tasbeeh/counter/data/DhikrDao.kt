package com.tasbeeh.counter.data

import androidx.room.Dao
import androidx.room.Delete
import androidx.room.Insert
import androidx.room.OnConflictStrategy
import androidx.room.Query
import androidx.room.Update
import kotlinx.coroutines.flow.Flow

@Dao
interface DhikrDao {

    @Query("SELECT * FROM dhikrs ORDER BY updatedAt DESC")
    fun observeAll(): Flow<List<Dhikr>>

    @Insert(onConflict = OnConflictStrategy.REPLACE)
    suspend fun insert(dhikr: Dhikr): Long

    @Update
    suspend fun update(dhikr: Dhikr)

    @Delete
    suspend fun delete(dhikr: Dhikr)
}
