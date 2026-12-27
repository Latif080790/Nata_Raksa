"""Pemeriksaan lokal YAML dan konsistensi snapshot 011, tanpa menulis ulang kontrak."""
import hashlib, json, sys
from pathlib import Path
import yaml
from jsonschema import Draft202012Validator,FormatChecker

base=Path(__file__).resolve().parents[1]/'contracts'
snap=json.loads((base/'baseline.json').read_text(encoding='utf8'))
def check(ok,msg):
    if not ok: raise ValueError(msg)
raw=(base/snap['file']).read_bytes()
check(hashlib.sha256(raw).hexdigest()==snap['sha256'],'Kontrak berubah, lakukan review dan perbarui snapshot terpisah')
doc=yaml.safe_load(raw)
check(doc['openapi']=='3.1.0' and doc['info']['version']==snap['version'],'Versi berbeda')
def resolve(ref):
    check(ref.startswith('#/'),'Referensi eksternal tidak diizinkan pada snapshot')
    obj=doc
    for token in ref[2:].split('/'):
        obj=obj[token.replace('~1','/').replace('~0','~')]
    return obj
def walk(obj):
    if isinstance(obj,dict):
        if '$ref' in obj:
            resolve(obj['$ref'])
            yield obj['$ref']
        for v in obj.values():yield from walk(v)
    elif isinstance(obj,list):
        for v in obj:yield from walk(v)
refs=list(walk(doc))
ops={}
for path,methods in doc['paths'].items():
    for method,o in methods.items():
        if method not in ['get','put','post','delete','options','head','patch','trace']:continue
        name=o['operationId']
        check(name not in ops,'operationId ganda '+name)
        ops[name]=o
        if name not in snap['selected']:continue
        target=snap['selected'][name]
        headers=[p['name'] for p in o['parameters'] if p['in']=='header' and p['required']]
        codes=[int(s) for s in o['responses'] if s.startswith('2')]
        check([method.upper(),path,codes,headers]==[target['method'],target['path'],[target['status']],target['headers']],name)
check(len(doc['paths'])==snap['paths'] and len(ops)==snap['operations'] and len(refs)==snap['refs'],'Jumlah berubah')
check(set(snap['selected'])<=set(ops),'Operasi awal tidak lengkap')
print(len(doc['paths']),'path,',len(ops),'operationId unik,',len(refs),'referensi lokal terurai')
print(len(snap['selected']),'operasi cocok dengan metode, path, status sukses dan header wajib')
def validate(schema,body):
    Draft202012Validator({'components':doc['components'],'$ref':'#/components/schemas/'+schema},format_checker=FormatChecker()).validate(body)
count=0
for name in snap['selected']:
    op=ops[name]
    for block in [op.get('requestBody',{}),*op['responses'].values()]:
        for media in block.get('content',{}).values():
            if 'example' in media:
                validate(media['schema']['$ref'].split('/')[-1],media['example'])
                count+=1
print(count,'contoh inline cocok dengan skema JSON terkait')
print('Cakupan terbatas. Belum memvalidasi seluruh spesifikasi OpenAPI atau server.')
