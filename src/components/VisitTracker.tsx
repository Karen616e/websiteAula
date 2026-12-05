import { useEffect, useRef } from "react";
import { useLocation } from "react-router-dom";

// Endpoint PHP que guarda el conteo (public/api/visitas.php)
const ENDPOINT = `${import.meta.env.BASE_URL}api/visitas.php`;
const CLAVE_SESION = "aula_cisco_visita";

/**
 * Registra un hit cada vez que se muestra una página del sitio.
 * El primer hit de cada sesión del navegador además cuenta como "visita".
 * Solo funciona en producción (en `npm run dev` no hay PHP).
 */
export default function VisitTracker() {
  const { pathname } = useLocation();
  const ultimaRuta = useRef<string | null>(null);

  useEffect(() => {
    if (!import.meta.env.PROD) return;
    // "/" siempre redirige a "/inicio": no se cuenta para no duplicar
    if (pathname === "/") return;
    // Evita el doble conteo de StrictMode o de re-renderizados en la misma ruta
    if (ultimaRuta.current === pathname) return;
    ultimaRuta.current = pathname;

    let nueva = false;
    try {
      if (!sessionStorage.getItem(CLAVE_SESION)) {
        sessionStorage.setItem(CLAVE_SESION, "1");
        nueva = true;
      }
    } catch {
      // sessionStorage no disponible (modo privado estricto): solo se cuenta el hit
    }

    const cuerpo = JSON.stringify({ nueva });
    try {
      if (navigator.sendBeacon?.(ENDPOINT, new Blob([cuerpo], { type: "application/json" }))) {
        return;
      }
    } catch {
      // si sendBeacon falla, se intenta con fetch
    }
    fetch(ENDPOINT, {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: cuerpo,
      keepalive: true,
    }).catch(() => {
      // el contador nunca debe romper la página
    });
  }, [pathname]);

  return null;
}
