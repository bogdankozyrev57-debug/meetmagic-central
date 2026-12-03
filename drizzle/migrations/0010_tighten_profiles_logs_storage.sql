DROP POLICY IF EXISTS profiles_public_read ON public.profiles;
CREATE POLICY profiles_public_names_read ON public.profiles FOR SELECT TO anon, authenticated
USING (
  EXISTS (SELECT 1 FROM public.reviews v WHERE v.user_id = profiles.id)
  OR EXISTS (SELECT 1 FROM public.events e WHERE e.organizer_id = profiles.id AND e.is_published)
);
CREATE POLICY profiles_member_read ON public.profiles FOR SELECT TO authenticated
USING (
  id = (select auth.uid())
  OR (select public.has_role((select auth.uid()), 'admin'))
  OR EXISTS (SELECT 1 FROM public.registrations r JOIN public.events e ON e.id = r.event_id
             WHERE r.user_id = profiles.id AND e.organizer_id = (select auth.uid()))
);

DROP POLICY IF EXISTS error_logs_insert ON public.error_logs;
CREATE POLICY error_logs_insert ON public.error_logs FOR INSERT TO anon, authenticated
WITH CHECK (
  (user_id IS NULL OR user_id = (select auth.uid()))
  AND source IN ('client','server')
  AND char_length(message) <= 2000
  AND (stack IS NULL OR char_length(stack) <= 10000)
  AND (url IS NULL OR char_length(url) <= 2000)
  AND (user_agent IS NULL OR char_length(user_agent) <= 500)
);

DROP POLICY IF EXISTS backups_read ON storage.objects;
CREATE POLICY backups_read ON storage.objects FOR SELECT TO authenticated
USING (bucket_id = 'backups' AND (select public.has_role((select auth.uid()), 'admin')));

DROP POLICY IF EXISTS avatars_auth_read ON storage.objects;
CREATE POLICY avatars_auth_read ON storage.objects FOR SELECT TO authenticated
USING (bucket_id = 'avatars' AND (
  (storage.foldername(name))[1] = (select auth.uid())::text
  OR (select public.has_role((select auth.uid()), 'admin'))
));