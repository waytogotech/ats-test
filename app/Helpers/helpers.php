<?php

if (! function_exists('data_res')) {

    function data_res($status, $message, $data = null)
    {
        return [
            'status'  => $status,
            'message' => $message,
            'data'    => $data,
        ];
    }
}
