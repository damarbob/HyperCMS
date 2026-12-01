<?php

// Yang dikatakan content API saat sebuah permintaan tidak bisa dijawab.
return [
    'numberInvalid'  => 'Parameter {name} harus berupa bilangan bulat dari {min} sampai {max}.',
    'statusInvalid'  => 'Parameter status harus salah satu dari: {values}.',
    'sortInvalid'    => 'Parameter sort harus berupa id isian, dengan tanda minus di depan untuk urutan menurun.',
    'sortNotIndexed' => 'Isian {field} tidak bisa dipakai untuk mengurutkan. Pakai salah satu dari: {indexed}.',
    'filterInvalid'  => 'Parameter filter harus ditulis sebagai filter[isian][operator]=nilai.',
    'listInvalid'    => 'Parameter {name} harus berupa daftar id isian yang dipisahkan koma.',
    'unknownField'   => 'Parameter {name} menyebut {field}, yang tidak tersedia di sini. Pakai salah satu dari: {fields}.',
    'modelNotFound'  => 'Model itu tidak ada.',
    'entryNotFound'  => 'Entri itu tidak ada.',
    'noSlugField'    => 'Model ini tidak punya isian slug, jadi entri tidak bisa dicari lewat slug.',
    'slugNotIndexed' => 'Isian slug model ini belum diindeks, jadi entri belum bisa dicari lewat slug.',
    'draftNotAllowed' => 'Pemanggil ini tidak boleh membaca entri yang belum terbit.',
    'statusNotReady' => 'Status entri model ini masih diindeks, jadi belum ada yang bisa diberikan. Coba lagi sebentar lagi.',
    'notAllowed'     => 'Akun atau token ini tidak bisa membaca konten.',
];
