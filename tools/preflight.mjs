import {existsSync,statSync} from 'node:fs'
const needed=['db/baseline/01_schema.sql','db/baseline/02_controls.sql','api/artisan','api/composer.lock','web/package-lock.json','ops/compose.yaml']
for(const name of needed){
 const path=new URL('../'+name,import.meta.url)
 const present=existsSync(path)&&statSync(path).isFile()&&statSync(path).size>0
 console.log(present?'ADA':'BELUM ADA',name)
 if(!present)process.exitCode=2
}
console.log('Pemeriksaan keberadaan berkas saja. Verifikasi asal, isi dan uji integrasi tetap diperlukan.')
