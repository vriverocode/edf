-- Sincroniza bookings.tag_dpt con el rent_type del departamento asociado.
-- Incluye reservas con soft delete. Es idempotente.
UPDATE bookings b
INNER JOIN departaments d ON d.id = b.departament_id
SET b.tag_dpt = d.rent_type
WHERE b.tag_dpt IS NULL
   OR b.tag_dpt <> d.rent_type;
