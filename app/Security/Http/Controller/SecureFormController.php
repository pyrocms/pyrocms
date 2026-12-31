<?php namespace App\Security\Http\Controller;

use Anomaly\Streams\Platform\Http\Controller\FormController;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Routing\Redirector;
use Illuminate\Session\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cookie;

/**
 * Class SecureFormController
 *
 * Prevents unauthenticated arbitrary session key injection and `_flash.new`
 * tampering when `POST /form/handle/{key}` hits an expired or missing form
 * cache entry by isolating flashed request inputs inside `_old_input`.
 */
class SecureFormController extends FormController
{
    /**
     * Handle the form submission safely.
     *
     * @param  Repository $cache
     * @param  Redirector $redirect
     * @param  Store      $session
     * @param  string     $key
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Repository $cache, Redirector $redirect, Store $session, $key)
    {
        Cookie::queue('http_cache_proxy', true, 0.1);

        if (!$cache->get('form::' . $key)) {
            $this->messages->error('streams::message.form_expired');

            // Isolate user-supplied fields in `_old_input` instead of flashing
            // arbitrary keys (e.g. `login_web_*`, `_flash.new`) into root session.
            $session->flashInput(
                Arr::except($this->request->input(), ['_token', '_method'])
            );

            return $redirect->back();
        }

        return parent::handle($cache, $redirect, $session, $key);
    }
}
