DROP POLICY IF EXISTS error_logs_insert ON public.error_logs;
CREATE POLICY error_logs_insert ON public.error_logs FOR INSERT TO anon, authenticated
WITH CHECK (
  (user_id IS NULL OR user_id = (select auth.uid()))
  AND char_length(source) BETWEEN 1 AND 64
  AND char_length(message) <= 2000
  AND (stack IS NULL OR char_length(stack) <= 10000)
  AND (url IS NULL OR char_length(url) <= 2000)
  AND (user_agent IS NULL OR char_length(user_agent) <= 500)
);