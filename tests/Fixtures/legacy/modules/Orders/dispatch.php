<?php

function run_action($name, $request)
{
    $handler = 'action_' . $name;
    if (!is_callable($handler)) {
        return false;
    }

    return $handler($request);
}

class Action_Runner
{
    function run($controller, $method, $request)
    {
        $object = new $controller();

        return call_user_func_array(array($object, $method), array($request));
    }
}
